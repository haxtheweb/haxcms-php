<?php
// Reading a schedule someone made elsewhere (PHP). Mirrors src/nodejs/import.js; both must read a file the same way.
// Nothing here stores anything: it turns the text of a .csv or .ics file into rows and says what is odd about each.
class EventsImport {
  const MAX_BYTES = 1000000;
  const MAX_ROWS = 500;
  const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];
  // the names a column goes by, written without spaces or capitals
  const COLUMNS = [
    'title' => ['title', 'event', 'eventname', 'eventtitle', 'name', 'summary', 'subject', 'activity', 'game'],
    'date' => ['date', 'startdate', 'day', 'when', 'eventdate', 'startson'],
    'start' => ['starttime', 'time', 'start', 'begin', 'begins', 'from'],
    'endDate' => ['enddate', 'endson'],
    'end' => ['endtime', 'end', 'ends', 'finish', 'to', 'until'],
    'venue' => ['venue', 'location', 'place', 'where', 'facility', 'site', 'rink', 'arena', 'building', 'venuename'],
    'room' => ['room', 'field', 'sheet', 'court', 'space'],
    'address' => ['address'],
    'group' => ['group', 'team', 'section', 'track', 'division', 'class'],
    'category' => ['category', 'type', 'kind', 'eventtype'],
    'description' => ['description', 'notes', 'details', 'comments', 'comment'],
    'status' => ['status'],
    'id' => ['id', 'uid', 'eventid'],
    'zone' => ['timezone', 'tz', 'zone'],
  ];
  // what many places are called, so sharing one of these words says nothing
  const GENERIC = ['arena', 'building', 'center', 'centre', 'church', 'community', 'complex', 'court', 'facility', 'field', 'fields', 'gymnasium', 'hall', 'high', 'house', 'library', 'park', 'pavilion', 'place', 'recreation', 'rink', 'room', 'school', 'sheet', 'sports', 'stadium', 'street', 'theater', 'theatre', 'university'];
  // zones as Outlook names them
  const WINDOWS_ZONES = [
    'Eastern Standard Time' => 'America/New_York', 'Central Standard Time' => 'America/Chicago', 'Mountain Standard Time' => 'America/Denver', 'US Mountain Standard Time' => 'America/Phoenix',
    'Pacific Standard Time' => 'America/Los_Angeles', 'Alaskan Standard Time' => 'America/Anchorage', 'Hawaiian Standard Time' => 'Pacific/Honolulu', 'Atlantic Standard Time' => 'America/Halifax',
    'GMT Standard Time' => 'Europe/London', 'W. Europe Standard Time' => 'Europe/Berlin', 'Romance Standard Time' => 'Europe/Paris', 'Central Europe Standard Time' => 'Europe/Budapest',
    'Central European Standard Time' => 'Europe/Warsaw', 'FLE Standard Time' => 'Europe/Kiev', 'India Standard Time' => 'Asia/Kolkata', 'China Standard Time' => 'Asia/Shanghai',
    'Tokyo Standard Time' => 'Asia/Tokyo', 'AUS Eastern Standard Time' => 'Australia/Sydney', 'New Zealand Standard Time' => 'Pacific/Auckland',
  ];
  const EXACT = '/^\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/D';

  // a date, a time, a zone or a name is never longer: past this it is not looked into, so an odd file can't keep a server busy
  const LONG = 100;

  public static function clean($v) {
    $s = trim((string) $v);
    // the spaces trim() does not know, from the outside in
    if (preg_match('/^[\p{Z}\s\x{FEFF}]++/u', $s, $m)) { $s = substr($s, strlen($m[0])); }
    $end = strlen($s);
    while ($end > 0) {
      // the last character starts at its first byte
      $at = $end - 1;
      while ($at > 0 && (ord($s[$at]) & 0xC0) === 0x80) { $at--; }
      if (!preg_match('/^[\p{Z}\s\x{FEFF}]$/uD', substr($s, $at, $end - $at))) { break; }
      $end = $at;
    }
    return substr($s, 0, $end);
  }
  private static function size($s) { return strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')) / 2; }
  /** The same with every run of spaces as one plain space: spreadsheets put unbreakable ones in "6:00 PM". */
  private static function flat($v) { return preg_replace('/[\p{Z}\s]+/u', ' ', self::clean($v)); }
  /** A name with only its letters and digits, for comparing. */
  public static function plain($s) { return self::clean(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $s, 'UTF-8'))); }
  public static function first($s, $n) { return mb_substr($s, 0, $n, 'UTF-8'); }
  /** The words that tell names apart on purpose: numbers and letters, as in "U12", "Team A" and "Rink 2". */
  private static function marks($s) { return implode(' ', array_filter(explode(' ', $s), function ($w) { return preg_match('/[0-9]/', $w) || mb_strlen($w, 'UTF-8') < 3; })); }
  /** How many letters have to change to make one name the other. */
  private static function distance($a, $b) {
    $x = mb_str_split($a, 1, 'UTF-8');
    $y = mb_str_split($b, 1, 'UTF-8');
    $row = range(0, count($y));
    foreach ($x as $i => $cx) {
      $next = [$i + 1];
      foreach ($y as $j => $cy) { $next[] = min($next[$j] + 1, $row[$j + 1] + 1, $row[$j] + ($cx === $cy ? 0 : 1)); }
      $row = $next;
    }
    return $row[count($y)];
  }
  /** Whether one name looks like a slip for the other. Names marked apart ("U12" and "U14", "Team A" and "Team B") are never one. */
  public static function typo($a, $b) {
    $x = self::plain($a);
    $y = self::plain($b);
    $n = min(mb_strlen($x, 'UTF-8'), mb_strlen($y, 'UTF-8'));
    if (max(self::size($x), self::size($y)) > self::LONG) { return false; }
    return $x !== $y && self::marks($x) === self::marks($y) && $n >= 4 && self::distance($x, $y) <= ($n >= 8 ? 2 : 1);
  }
  /** Whether two places may be one: a slip, or they share a word that is not just what such places are called. */
  public static function alike($a, $b) {
    $x = self::plain($a);
    $y = self::plain($b);
    if ($x === $y || (self::marks($x) !== '' && self::marks($y) !== '' && self::marks($x) !== self::marks($y))) { return false; }
    $words = array_filter(explode(' ', $x), function ($w) { return mb_strlen($w, 'UTF-8') >= 4 && !in_array($w, self::GENERIC, true); });
    return self::typo($a, $b) || (bool) array_intersect(explode(' ', $y), $words);
  }
  public static function placeholder($title) { return preg_match('/^\?+$/D', $title) || preg_match('/(^|[^\p{L}\p{N}])(tbd|tba|tbc|hold|placeholder)($|[^\p{L}\p{N}])/iuD', $title); }
  private static function cutOff($title) { return preg_match('/(…|\.\.\.|[-,:(\/&])$/uD', $title) || substr_count($title, '(') > substr_count($title, ')'); }

  // ---- CSV ----
  /** The rows of a CSV, each [n: its row in the sheet, cells]. Commas, semicolons and tabs are all in use. */
  public static function csvRows($source) {
    $s = preg_replace('/^\x{FEFF}/u', '', $source);
    $size = strlen($s);
    $count = [',' => 0, ';' => 0, "\t" => 0];
    $quoted = false;
    for ($i = 0; $i < $size; $i++) {
      $c = $s[$i];
      if ($c === '"') { $quoted = !$quoted; }
      elseif (!$quoted && ($c === "\n" || $c === "\r") && array_sum($count) > 0) { break; }
      elseif (!$quoted && isset($count[$c])) { $count[$c]++; }
    }
    $mark = ',';
    foreach ([';', "\t"] as $c) { if ($count[$c] > $count[$mark]) { $mark = $c; } }
    $rows = [];
    $cells = [];
    $cell = '';
    $n = 1;
    $quoted = false;
    $endRow = function () use (&$rows, &$cells, &$cell, &$n) {
      $cells[] = self::clean($cell);
      if (array_filter($cells, function ($x) { return $x !== ''; })) { $rows[] = ['n' => $n, 'cells' => $cells]; }
      $cells = [];
      $cell = '';
      $n++;
    };
    for ($i = 0; $i < $size; $i++) {
      $c = $s[$i];
      if ($quoted) {
        if ($c !== '"') { $cell .= $c; }
        elseif (($s[$i + 1] ?? '') === '"') { $cell .= '"'; $i++; }
        else { $quoted = false; }
      } elseif ($c === '"' && self::clean($cell) === '') { $quoted = true; $cell = ''; }
      elseif ($c === $mark) { $cells[] = self::clean($cell); $cell = ''; }
      elseif ($c === "\n" || $c === "\r") {
        if ($c === "\r" && ($s[$i + 1] ?? '') === "\n") { $i++; }
        $endRow();
      } else { $cell .= $c; }
    }
    $endRow();
    return $rows;
  }
  /** The row that names the columns, among the first ten, and where each one is; null when there is none. */
  public static function columnsOf($rows) {
    for ($r = 0; $r < min(10, count($rows)); $r++) {
      $at = [];
      foreach ($rows[$r]['cells'] as $i => $cell) {
        $name = str_replace(' ', '', self::plain($cell));
        foreach (self::COLUMNS as $key => $names) { if (!isset($at[$key]) && in_array($name, $names, true)) { $at[$key] = $i; break; } }
      }
      if (isset($at['title']) && (isset($at['date']) || isset($at['start']))) { return ['row' => $r, 'at' => $at]; }
    }
    return null;
  }
  private static function month($word) {
    $w = strtolower($word);
    if (strlen($w) < 3) { return 0; }
    foreach (self::MONTHS as $i => $m) { if (strncmp($m, $w, strlen($w)) === 0 || ($w === 'sept' && $m === 'september')) { return $i + 1; } }
    return 0;
  }
  /**
   * A date at the start of what was written: [date, rest, noYear], or null. A date like 3/4/2027 is read by $dates,
   * "mdy" or "dmy". Without a year it is the next such day.
   */
  public static function dateIn($written, $dates, $today, $isDate) {
    if (self::size($written) > self::LONG) { return null; }
    $s = preg_replace('/^(mon|tue|wed|thu|fri|sat|sun)[a-z]*\.?,?\s+/i', '', self::flat($written));
    $y = '';
    if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(?!\d)/', $s, $hit)) { [, $y, $m, $d] = $hit; }
    elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4}|\d{2})(?!\d)/', $s, $hit)) { [, $m, $d, $y] = $hit; }
    elseif (preg_match('/^(\d{1,2})\/(\d{1,2})(?![\d\/])/', $s, $hit)) { [, $m, $d] = $hit; }
    if ($hit) {
      if (strlen($hit[1]) < 4 && $dates === 'dmy') { [$m, $d] = [$d, $m]; }
    } elseif (preg_match('/^([a-z]{3,9})\.?\s+(\d{1,2})(?:st|nd|rd|th)?(?!\d)(?:,?\s+(\d{4})(?!\d))?/i', $s, $hit) && self::month($hit[1])) {
      [$m, $d, $y] = [self::month($hit[1]), $hit[2], $hit[3] ?? ''];
    } elseif (preg_match('/^(\d{1,2})(?:st|nd|rd|th)?[\s-]+([a-z]{3,9})\.?(?:,?[\s-]+(\d{4}|\d{2})(?![\d:]))?/i', $s, $hit) && self::month($hit[2])) {
      [$d, $m, $y] = [$hit[1], self::month($hit[2]), $hit[3] ?? ''];
    } else { return null; }
    $rest = self::clean(preg_replace('/^(\s*(,|@|-|T(?=\d)|at\s))+/i', '', substr($s, strlen($hit[0]))));
    $make = function ($year) use ($m, $d) { return sprintf('%s-%02d-%02d', $year, $m, $d); };
    if ($y !== '') { $date = $make(strlen($y) === 2 ? "20$y" : $y); return $isDate($date) ? ['date' => $date, 'rest' => $rest, 'noYear' => false] : null; }
    $year = (int) substr($today, 0, 4);
    // the 29th of February may be some years off
    for ($i = 0; $i < 9; $i++) { $date = $make($year + $i); if ($isDate($date) && $date >= $today) { return ['date' => $date, 'rest' => $rest, 'noYear' => true]; } }
    return null;
  }
  /** Which way round a file writes 3/4/2027: "mdy", "dmy", or "" when nothing in it says. Null when it has no such dates. */
  public static function datesIn($cells) {
    $first = $second = $any = false;
    foreach ($cells as $c) {
      if (self::size($c) > self::LONG || !preg_match('/^(?:[a-z]{3,9}\.?,?\s+)?(\d{1,2})[-\/.](\d{1,2})(?:[-\/.](?:\d{4}|\d{2}))?(?!\d)/i', self::flat($c), $hit)) { continue; }
      $any = true;
      if ((int) $hit[1] > 12) { $first = true; }
      if ((int) $hit[2] > 12) { $second = true; }
    }
    return !$any ? null : ($first === $second ? '' : ($first ? 'dmy' : 'mdy'));
  }
  /** A time or a span of time: [start, end, unsure], [open => true] for one not known yet, null for nothing, false when it can't be read. */
  public static function timeIn($written) {
    if (self::size($written) > self::LONG) { return false; }
    $s = str_replace('.', '', mb_strtolower(self::flat($written), 'UTF-8'));
    if ($s === '' || $s === 'all day' || $s === 'allday') { return null; }
    if (preg_match('/^(tbd|tba|tbc|\?+)$/D', $s)) { return ['open' => true]; }
    $both = preg_split('/\s*(?:-|–|—|\bto\b)\s*/u', $s);
    if (count($both) > 2) { return false; }
    $read = [];
    foreach ($both as $x) {
      if ($x === 'noon' || $x === 'midnight') { $read[] = ['h' => $x === 'noon' ? 12 : 0, 'm' => 0, 'half' => 'set', 'short' => false]; continue; }
      if (!preg_match('/^(\d{1,2})(?::?(\d{2}))?(?::\d{2})?\s*([ap])?m?$/D', $x, $hit)) { return false; }
      $h = (int) $hit[1];
      $minutes = $hit[2] ?? '';
      $half = $hit[3] ?? '';
      if ((int) $minutes > 59 || $h > 23 || ($half !== '' && ($h < 1 || $h > 12)) || ($minutes === '' && $half === '' && count($both) === 1)) { return false; }
      $read[] = ['h' => $h, 'm' => (int) $minutes, 'half' => $half, 'short' => $h > 0 && $h < 7 && strlen($hit[1]) === 1];
    }
    $at = function ($t, $half) { return ($half === 'p' || $half === 'a' ? $t['h'] % 12 + ($half === 'p' ? 12 : 0) : $t['h']) * 60 + $t['m']; };
    $say = function ($t) { return sprintf('%02d:%02d', intdiv($t, 60), $t % 60); };
    $a = $read[0];
    $start = $at($a, $a['half']);
    $unsure = $a['short'] && $a['half'] === '';
    if (!isset($read[1])) { return ['start' => $say($start), 'end' => '', 'unsure' => $unsure]; }
    $b = $read[1];
    $end = $at($b, $b['half']);
    // "6-7:30 pm" is one half of the day for both, "11-1 pm" is not
    if ($a['half'] === '' && ($b['half'] === 'a' || $b['half'] === 'p') && $a['h'] >= 1 && $a['h'] <= 12) {
      $start = $at($a, $b['half']);
      if ($start > $end) { $start = $at($a, $b['half'] === 'p' ? 'a' : 'p'); }
      $unsure = false;
    }
    return ['start' => $say($start), 'end' => $say($end), 'unsure' => $unsure];
  }
  private static function statusIn($s) {
    $x = mb_strtolower($s, 'UTF-8');
    if (strpos($x, 'cancel') !== false) { return 'cancelled'; }
    if (strpos($x, 'postpone') !== false) { return 'postponed'; }
    return preg_match('/tentative|tbd|tba|tbc|hold|unconfirmed/', $x) ? 'tentative' : ($x === '' ? '' : 'scheduled');
  }
  private static function blank($n) {
    return ['n' => $n, 'id' => '', 'title' => '', 'start' => '', 'end' => '', 'zone' => '', 'status' => '', 'venue' => '', 'room' => '', 'address' => '', 'group' => '', 'category' => '', 'description' => '', 'repeats' => '', 'skip' => '', 'cancelledOn' => '', 'flags' => [], 'error' => ''];
  }

  /** The events in a CSV. $h: isDate, known, nextDay; $how: dates, zone, today. */
  public static function fromCsv($rows, $found, $how, $h) {
    $out = [];
    foreach (array_slice($rows, $found['row'] + 1) as $row) { $out[] = self::csvEvent($row, $found['at'], $how, $h); }
    return $out;
  }
  private static function csvEvent($row, $at, $how, $h) {
    $cell = function ($key) use ($row, $at) { return isset($at[$key]) ? $row['cells'][$at[$key]] ?? '' : ''; };
    $e = self::blank($row['n']);
    foreach (['title', 'id', 'venue', 'room', 'address', 'group', 'category', 'description'] as $k) { $e[$k] = $cell($k); }
    $e['status'] = self::statusIn($cell('status'));
    $e['zone'] = $how['zone'];
    $zone = $cell('zone');
    if ($zone !== '') { if ($h['known']($zone)) { $e['zone'] = $zone; } else { $e['flags'][] = 'Time zone "' . self::first($zone, 40) . "\" is not known; taken as {$how['zone']}"; } }
    $written = $cell('date') !== '' ? $cell('date') : $cell('start');
    $day = self::dateIn($written, $how['dates'], $how['today'], $h['isDate']);
    if (!$day) { $e['error'] = $written !== '' ? 'Can\'t read the date "' . self::first($written, 40) . '"' : 'It has no date'; return $e; }
    if ($day['noYear']) { $e['flags'][] = 'No year; taken as ' . substr($day['date'], 0, 4); }
    $timeText = $cell('date') !== '' && $cell('start') !== '' ? $cell('start') : $day['rest'];
    $exact = (bool) preg_match(self::EXACT, $timeText);
    $time = $exact ? null : self::timeIn($timeText);
    if ($time === false) { $e['error'] = 'Can\'t read the time "' . self::first($timeText, 40) . '"'; return $e; }
    if (isset($time['open'])) { $e['flags'][] = 'Its time is not known yet; added as tentative, all day'; $e['status'] = $e['status'] !== '' ? $e['status'] : 'tentative'; }
    if (!empty($time['unsure'])) { $e['flags'][] = "Morning or evening? Taken as {$time['start']}"; }
    $timed = $exact || isset($time['start']);
    $e['start'] = $exact ? "{$day['date']}T$timeText" : ($timed ? "{$day['date']} {$time['start']}" : $day['date']);
    // an end may be a date, a time or both
    $endCell = $cell('end');
    $endsOn = self::dateIn($cell('endDate') !== '' ? $cell('endDate') : $endCell, $how['dates'], $day['date'], $h['isDate']);
    $endText = $endsOn && $cell('endDate') === '' ? $endsOn['rest'] : ($endCell !== '' ? $endCell : ($endsOn ? $endsOn['rest'] : ''));
    $endExact = (bool) preg_match(self::EXACT, $endText);
    $endTime = $endExact ? null : self::timeIn($endText);
    if ($endTime === false) { $e['flags'][] = 'Can\'t read its end "' . self::first($endText, 40) . '"; left empty'; }
    $ends = isset($endTime['start']) ? $endTime['start'] : ($timed && !$exact ? $time['end'] : '');
    $last = $endsOn ? $endsOn['date'] : $day['date'];
    if ($timed && $endExact) { $e['end'] = "{$last}T$endText"; }
    elseif ($timed && $ends !== '') {
      // it goes past midnight
      $e['end'] = (!$endsOn && !$exact && $ends < $time['start'] ? $h['nextDay']($last) : $last) . " $ends";
    } elseif (!$timed && $endsOn && $last !== $day['date']) { $e['end'] = $last; }
    return $e;
  }

  // ---- iCalendar (RFC 5545) ----
  /** One line as [name, params, value]; a colon or semicolon inside quotes is part of what is quoted. */
  private static function property($line) {
    $pieces = [];
    $quoted = false;
    $from = 0;
    for ($i = 0, $size = strlen($line); $i < $size; $i++) {
      $c = $line[$i];
      if ($c === '"') { $quoted = !$quoted; }
      elseif (!$quoted && ($c === ';' || $c === ':')) {
        $pieces[] = substr($line, $from, $i - $from);
        $from = $i + 1;
        if ($c === ':') {
          $params = [];
          foreach (array_slice($pieces, 1) as $x) { $eq = strpos($x, '='); if ($eq) { $params[strtoupper(substr($x, 0, $eq))] = str_replace('"', '', substr($x, $eq + 1)); } }
          return ['name' => strtoupper($pieces[0]), 'params' => $params, 'value' => substr($line, $from)];
        }
      }
    }
    return null;
  }
  private static function unescaped($s) {
    return self::clean(preg_replace_callback('/\\\\(.)/su', function ($m) { return $m[1] === 'n' || $m[1] === 'N' ? "\n" : $m[1]; }, $s));
  }
  private static function zoneIn($name, $known) {
    if ($name === '' || self::size($name) > self::LONG) { return ''; }
    if ($known($name)) { return $name; }
    if (isset(self::WINDOWS_ZONES[$name])) { return self::WINDOWS_ZONES[$name]; }
    // some programs put their own path in front: /example.org/20260101/America/New_York
    return preg_match('/[A-Za-z_]+\/[A-Za-z_]+(?:\/[A-Za-z_]+)?$/D', $name, $tail) && $known($tail[0]) ? $tail[0] : '';
  }
  /** An iCalendar time as it is written here: a date, or a date and time with a Z when it is in UTC. */
  private static function icsWhen($value) {
    if (!preg_match('/^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})?(Z)?)?$/D', self::clean($value), $hit)) { return ''; }
    $sec = $hit[6] ?? '';
    return "{$hit[1]}-{$hit[2]}-{$hit[3]}" . (isset($hit[4]) ? " {$hit[4]}:{$hit[5]}:" . ($sec === '' ? '00' : $sec) . ($hit[7] ?? '') : '');
  }
  /** The events in a calendar file. $h: isDate, known, when, said, ruleOf, nextDay, dayBefore, later; $how: zone. */
  public static function fromIcs($source, $how, $h) {
    $s = preg_replace('/\n[ \t]/', '', str_replace(["\r\n", "\r"], "\n", preg_replace('/^\x{FEFF}/u', '', $source)));
    $events = [];
    $own = '';
    $open = null;
    $inside = 0;
    foreach (explode("\n", $s) as $line) {
      $p = self::property($line);
      if (!$p) { continue; }
      if ($p['name'] === 'BEGIN') { if ($open !== null) { $inside++; } elseif (strtoupper($p['value']) === 'VEVENT') { $open = []; } }
      elseif ($p['name'] === 'END') {
        if ($open !== null && $inside) { $inside--; }
        elseif ($open !== null) { $events[] = $open; $open = null; }
      } elseif ($open === null && $p['name'] === 'X-WR-TIMEZONE') { $own = self::zoneIn(self::clean($p['value']), $h['known']); }
      elseif ($open !== null && !$inside) { if ($p['name'] === 'EXDATE') { $open['EXDATE'][] = $p; } elseif (!isset($open[$p['name']])) { $open[$p['name']] = $p; } }
    }
    $rows = [];
    $changed = [];
    foreach ($events as $i => $v) {
      $value = function ($k) use ($v) { return isset($v[$k]) ? self::unescaped($v[$k]['value']) : ''; };
      $e = self::blank($i + 1);
      $e['title'] = $value('SUMMARY');
      $e['id'] = $value('UID');
      $e['venue'] = preg_replace('/\n+/', ', ', $value('LOCATION'));
      $e['description'] = $value('DESCRIPTION');
      $e['category'] = isset($v['CATEGORIES']) ? self::unescaped(preg_split('/(?<!\\\\),/', $v['CATEGORIES']['value'])[0]) : '';
      $e['status'] = ['CANCELLED' => 'cancelled', 'TENTATIVE' => 'tentative', 'CONFIRMED' => 'scheduled'][self::clean(strtoupper($v['STATUS']['value'] ?? ''))] ?? '';
      $named = $v['DTSTART']['params']['TZID'] ?? '';
      $zone = self::zoneIn($named, $h['known']);
      $e['zone'] = $zone !== '' ? $zone : ($own !== '' ? $own : $how['zone']);
      if ($named !== '' && $zone === '') { $e['flags'][] = 'Time zone "' . self::first($named, 40) . "\" is not known; taken as {$e['zone']}"; }
      $start = isset($v['DTSTART']) ? $h['when'](self::icsWhen($v['DTSTART']['value']), $e['zone']) : null;
      if (!$start) { $e['error'] = 'It has no date that can be read'; $rows[] = $e; continue; }
      $e['start'] = $start;
      if (isset($v['DTEND'])) {
        $endZone = self::zoneIn($v['DTEND']['params']['TZID'] ?? '', $h['known']);
        $end = $h['when'](self::icsWhen($v['DTEND']['value']), $endZone !== '' ? $endZone : $e['zone']);
        // the last day of an all-day event is the one before its end
        if ($end) { $e['end'] = $h['isDate']($end) ? ($h['dayBefore']($end) > $start ? $h['dayBefore']($end) : '') : $end; }
      } elseif (isset($v['DURATION'])) {
        $ok = preg_match('/^\+?P(?:(\d{1,3})W)?(?:(\d{1,4})D)?(?:T(?:(\d{1,4})H)?(?:(\d{1,5})M)?(?:(\d{1,6})S)?)?$/D', strtoupper(self::clean($v['DURATION']['value'])), $d);
        $days = $ok ? (int) ($d[1] ?? 0) * 7 + (int) ($d[2] ?? 0) : 0;
        $seconds = $ok ? $days * 86400 + (int) ($d[3] ?? 0) * 3600 + (int) ($d[4] ?? 0) * 60 + (int) ($d[5] ?? 0) : 0;
        if ($h['isDate']($start)) { if ($days > 1) { $e['end'] = $h['later']($start, ($days - 1) * 86400); } }
        elseif ($seconds) { $e['end'] = $h['later']($start, $seconds); }
      }
      if (isset($v['RRULE'])) {
        $rule = $h['ruleOf']($v['RRULE']['value'], $start, $e['zone']);
        if (isset($rule['message'])) { $e['flags'][] = "It repeats in a way that can't be kept, so only the first is added. {$rule['message']}"; }
        else { $e['repeats'] = $rule['rule']; }
      }
      $dayOf = function ($p) use ($h, $e) { $t = $h['when'](self::icsWhen($p), $e['zone']); return $t ? substr($h['said']($t, $e['zone']), 0, 10) : ''; };
      if ($e['repeats'] !== '') {
        $days = [];
        foreach ($v['EXDATE'] ?? [] as $x) { foreach (explode(',', $x['value']) as $one) { $days[] = $dayOf($one); } }
        $e['skip'] = implode(' ', array_filter($days));
      }
      if (isset($v['RECURRENCE-ID'])) {
        // one date of an event that repeats, changed: that date is left out of the whole, and stands by itself
        $day = $dayOf($v['RECURRENCE-ID']['value']);
        if ($day !== '') { $changed[$e['id']][$e['status'] === 'cancelled' ? 'off' : 'skip'][] = $day; }
        if ($day !== '' && $e['status'] === 'cancelled') { continue; }
        $e['id'] = "{$e['id']}/$day";
        $e['repeats'] = '';
        $e['skip'] = '';
      }
      $rows[] = $e;
    }
    foreach ($rows as $i => $e) {
      if (!isset($changed[$e['id']]) || $e['repeats'] === '') { continue; }
      $rows[$i]['skip'] = self::clean($e['skip'] . ' ' . implode(' ', $changed[$e['id']]['skip'] ?? []));
      $rows[$i]['cancelledOn'] = implode(' ', $changed[$e['id']]['off'] ?? []);
    }
    return $rows;
  }
  /** What a person should look at, whatever the file: names that were cut, and events that are only being held. */
  public static function look($e) {
    if ($e['error'] === '' && $e['title'] === '') { $e['error'] = 'It has no title'; }
    if ($e['error'] !== '') { return $e; }
    if (self::placeholder($e['title'])) {
      $e['flags'][] = 'A placeholder; added as tentative';
      $e['status'] = $e['status'] === 'cancelled' ? $e['status'] : 'tentative';
    } elseif (self::cutOff($e['title'])) { $e['flags'][] = 'Its title may be cut off'; }
    return $e;
  }
}
