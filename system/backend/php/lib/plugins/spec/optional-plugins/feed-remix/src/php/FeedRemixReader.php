<?php
// Reading a feed (RSS 2.0, RSS 1.0, Atom). Mirrors src/nodejs/feed.js: text in, plain data out.
// Security (XML): this reads tags and text only. A document's own entities are never defined or expanded, nothing it names is
// fetched, and every step moves forward, so a hostile feed costs no more than its length.
class FeedRemixReader {
  const MAX_BYTES = 5242880;
  const MAX_ITEMS = 50;
  const MAX_DEPTH = 60;
  const MAX_NODES = 100000;
  const NAMED = ['amp' => '&', 'lt' => '<', 'gt' => '>', 'quot' => '"', 'apos' => "'", 'nbsp' => ' ', 'hellip' => '…', 'mdash' => '—', 'ndash' => '–', 'lsquo' => '‘', 'rsquo' => '’', 'ldquo' => '“', 'rdquo' => '”', 'laquo' => '«', 'raquo' => '»', 'bull' => '•', 'middot' => '·', 'copy' => '©', 'reg' => '®', 'trade' => '™', 'deg' => '°', 'euro' => '€', 'pound' => '£'];
  const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
  const ZONES = ['est' => -5, 'edt' => -4, 'cst' => -6, 'cdt' => -5, 'mst' => -7, 'mdt' => -6, 'pst' => -8, 'pdt' => -7];

  private static function cut($v, $most) { return mb_substr($v, 0, $most, 'UTF-8'); }
  private static function decode($v) {
    return preg_replace_callback('/&(?:#(\d{1,7})|#[xX]([0-9a-fA-F]{1,6})|([a-zA-Z]{2,8}));/', function ($m) {
      if (isset($m[3])) { return self::NAMED[$m[3]] ?? $m[0]; }
      $n = $m[1] !== '' ? (int) $m[1] : hexdec($m[2]);
      return $n === 9 || $n === 10 || $n === 13 || ($n >= 32 && $n < 0xd800) || ($n > 0xdfff && $n <= 0x10ffff) ? mb_chr($n, 'UTF-8') : '';
    }, $v);
  }
  // a tag's attributes may hold < and > inside quotes, so a tag is matched by skipping quoted strings
  private static function strip($v) { return preg_replace('/<(?:[^<>"\']|"[^"<]*"|\'[^\'<]*\')*+>/', ' ', $v); }
  /** Markup or escaped markup to plain text on one line. */
  private static function plain($v) { return trim(preg_replace('/\s+/u', ' ', self::strip(self::decode(self::strip($v))))); }
  private static function web($v) { $s = trim($v); return preg_match('#^https?://[^\s"\'<>]+$#iuD', $s) && mb_strlen($s, 'UTF-8') <= 2000 ? $s : ''; }

  /** The elements of a document as objects { name, attrs, kids, text }, names in lower case, or null when it does not end where it should. */
  private static function tree($xml) {
    $node = function ($name) { return (object) ['name' => $name, 'attrs' => [], 'kids' => [], 'text' => '']; };
    $root = $node('');
    $stack = [$root];
    $nodes = 0;
    $i = 0;
    $length = strlen($xml);
    $skipTo = function ($mark, $from) use ($xml, $length) { $at = $from <= $length ? strpos($xml, $mark, $from) : false; return $at === false ? -1 : $at + strlen($mark); };
    $starts = function ($mark, $at) use ($xml) { return substr_compare($xml, $mark, $at, strlen($mark)) === 0; };
    while ($i < $length) {
      $lt = strpos($xml, '<', $i);
      if ($lt === false) { break; }
      $top = end($stack);
      if ($lt > $i) { $top->text .= self::decode(substr($xml, $i, $lt - $i)); }
      if ($starts('<![CDATA[', $lt)) {
        $i = $skipTo(']]>', $lt + 9);
        if ($i === -1) { return null; }
        $top->text .= substr($xml, $lt + 9, $i - 3 - $lt - 9);
      } elseif ($starts('<!--', $lt)) {
        $i = $skipTo('-->', $lt + 4);
      } elseif ($starts('<?', $lt)) {
        $i = $skipTo('?>', $lt + 2);
      } elseif ($starts('<!', $lt)) {
        // a document type: skipped whole, so an entity it defines stays an unknown name
        $end = strpos($xml, '>', $lt);
        $open = strpos($xml, '[', $lt);
        $i = $open !== false && $end !== false && $open < $end ? $skipTo(']>', $open) : $skipTo('>', $lt);
      } else {
        $end = $lt + 1;
        while ($end < $length) {
          $end += strcspn($xml, '"\'>', $end);
          if ($end >= $length || $xml[$end] === '>') { break; }
          $close = strpos($xml, $xml[$end], $end + 1);
          $end = $close === false ? $length : $close + 1;
        }
        if ($end >= $length) { return null; }
        $inside = substr($xml, $lt + 1, $end - $lt - 1);
        $i = $end + 1;
        $name = preg_match('#^/?([^\s/>]+)#', $inside, $m) ? preg_replace('/^atom:/', '', strtolower($m[1])) : '';
        if (str_starts_with($inside, '/')) {
          for ($at = count($stack) - 1; $at > 0 && $stack[$at]->name !== $name; $at--) { continue; }
          if ($at > 0) { array_splice($stack, $at); }
        } elseif ($name !== '') {
          if (++$nodes > self::MAX_NODES || count($stack) > self::MAX_DEPTH) { return null; }
          $new = $node($name);
          preg_match_all('/\s([A-Za-z_][\w:.-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', substr($inside, 0, 8000), $all, PREG_SET_ORDER);
          foreach ($all as $a) { $new->attrs[strtolower($a[1])] = self::decode(isset($a[3]) ? $a[3] : $a[2]); }
          $top->kids[] = $new;
          if (!str_ends_with($inside, '/')) { $stack[] = $new; }
        }
      }
      if ($i === -1) { return null; }
    }
    return $root;
  }
  private static function kids($node, $name) { return $node ? array_values(array_filter($node->kids, function ($k) use ($name) { return $k->name === $name; })) : []; }
  private static function all($node) { return $node->text . implode(' ', array_map([self::class, 'all'], $node->kids)); }
  /** The text of the first of these elements that has any. */
  private static function first($node, ...$names) {
    foreach ($names as $n) { foreach (self::kids($node, $n) as $k) { $t = self::all($k); if (trim($t) !== '') { return $t; } } }
    return '';
  }

  /** A feed's date (RFC 822 or ISO 8601) as an ISO date-time in UTC, or ''. */
  private static function when($value) {
    $s = trim($value);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,9})?)?\s?(Z|[+-]\d{2}:?\d{2})?)?$/iD', $s, $m)) {
      $p = [(int) $m[1], (int) $m[2], (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0)];
      $zone = $m[7] ?? '';
    } elseif (preg_match('/^(?:[a-z]{3,9},? )?(\d{1,2}) ([a-z]{3})[a-z]{0,6} (\d{4}|\d{2}) (\d{1,2}):(\d{2})(?::(\d{2}))?(?: ([a-z]{1,5}|[+-]\d{4}))?$/iD', preg_replace('/\s+/', ' ', $s), $m) && in_array(strtolower($m[2]), self::MONTHS, true)) {
      $p = [(int) $m[3] + (strlen($m[3]) === 2 ? ((int) $m[3] < 70 ? 2000 : 1900) : 0), array_search(strtolower($m[2]), self::MONTHS, true) + 1, (int) $m[1], (int) $m[4], (int) $m[5], (int) ($m[6] ?? 0)];
      $zone = $m[7] ?? '';
    } else { return ''; }
    if ($p[0] < 1970 || $p[1] < 1 || $p[1] > 12 || $p[2] < 1 || $p[2] > 31 || $p[3] > 23 || $p[4] > 59 || $p[5] > 60) { return ''; }
    $minutes = preg_match('/^([+-])(\d{2}):?(\d{2})$/D', $zone, $o) ? ($o[1] === '-' ? -1 : 1) * ((int) $o[2] * 60 + (int) $o[3]) : (self::ZONES[strtolower($zone)] ?? 0) * 60;
    return gmdate('Y-m-d\TH:i:s', gmmktime($p[3], $p[4], $p[5], $p[1], $p[2], $p[0]) - $minutes * 60) . '.000Z';
  }
  /** The page an item or a feed is about: Atom's alternate link, RSS's link, or a permanent guid. */
  private static function linkOf($node) {
    foreach (self::kids($node, 'link') as $l) {
      $href = self::web($l->attrs['href'] ?? '');
      if ($href !== '' && in_array($l->attrs['rel'] ?? '', ['', 'alternate'], true)) { return $href; }
      if (self::web($l->text) !== '') { return self::web($l->text); }
    }
    $guid = self::kids($node, 'guid')[0] ?? null;
    return $guid && strtolower($guid->attrs['ispermalink'] ?? '') !== 'false' ? self::web($guid->text) : '';
  }

  /** What a feed says: [title, items] or [error]. $name is what to call the feed when it has no title. */
  public static function readFeed($xml, $name) {
    if (strlen($xml) > self::MAX_BYTES) { return ['error' => 'The feed is too large to read']; }
    $doc = self::tree(preg_replace('/^\xEF\xBB\xBF/', '', $xml));
    if (!$doc) { return ['error' => 'The feed is not complete']; }
    $rss = self::kids($doc, 'rss')[0] ?? null;
    $rdf = self::kids($doc, 'rdf:rdf')[0] ?? null;
    $atom = self::kids($doc, 'feed')[0] ?? null;
    $channel = self::kids($rss ?: $rdf, 'channel')[0] ?? $atom;
    if (!$channel) { return ['error' => 'There is no RSS or Atom feed at this address']; }
    $title = self::cut(self::plain(self::first($channel, 'title')), 200);
    $title = $title !== '' ? $title : $name;
    $entries = $atom ? self::kids($atom, 'entry') : array_merge(self::kids($channel, 'item'), self::kids($rdf, 'item'));
    $items = [];
    foreach (array_slice($entries, 0, self::MAX_ITEMS) as $e) {
      $url = self::linkOf($e);
      $summary = self::plain(self::first($e, 'description', 'summary', 'content:encoded', 'content'));
      $said = self::cut(self::plain(self::first($e, 'title')), 300);
      $said = $said !== '' ? $said : self::cut($summary, 80);
      if ($said === '') { continue; }
      $tags = [];
      foreach (array_merge(self::kids($e, 'category'), self::kids($e, 'dc:subject')) as $c) {
        $t = self::cut(self::plain(($c->attrs['label'] ?? '') !== '' ? $c->attrs['label'] : (($c->attrs['term'] ?? '') !== '' ? $c->attrs['term'] : $c->text)), 80);
        if ($t !== '' && !in_array($t, $tags, true)) { $tags[] = $t; }
      }
      $by = self::kids($e, 'author')[0] ?? null;
      $author = self::first($e, 'dc:creator');
      $author = $author !== '' ? $author : self::first($by, 'name');
      $guid = trim(self::first($e, 'guid', 'id'));
      $items[] = [
        'id' => substr(hash('sha256', $guid !== '' ? $guid : ($url !== '' ? $url : $said)), 0, 16),
        'title' => $said,
        'url' => $url,
        'description' => mb_strlen($summary, 'UTF-8') > 300 ? self::cut($summary, 299) . '…' : $summary,
        'created' => self::when(self::first($e, 'pubdate', 'published', 'dc:date', 'updated')),
        'source' => $title,
        'author' => self::cut(self::plain($author !== '' ? $author : ($by ? $by->text : '')), 100),
        'tags' => array_slice($tags, 0, 20),
      ];
    }
    return ['title' => $title, 'items' => $items];
  }

  /** The document as UTF-8 text, by the encoding it names. */
  public static function textOf($bytes) {
    $latin = preg_match('/^[^<]{0,3}<\?xml[^>]*\sencoding=["\']([A-Za-z0-9_-]{1,20})["\']/', substr($bytes, 0, 200), $m) && preg_match('/^(iso-8859-1|windows-1252|latin1)$/i', $m[1]);
    return $latin ? mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252') : mb_scrub($bytes, 'UTF-8');
  }
}
