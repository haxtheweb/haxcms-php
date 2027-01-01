<?php
// Events (PHP). Mirrors src/nodejs/index.js; both must write identical bytes.
require_once __DIR__ . '/EventsImport.php';

class EventsPlugin {
  const DAY = 86400;
  const STATUSES = ['scheduled', 'tentative', 'cancelled', 'postponed'];
  const MAX_NODES = 50;
  const KEEP_PAST_DAYS = 365;
  // how far ahead a repeating event is written out in the files; every change and rebuild moves it on
  const AHEAD_DAYS = 730;
  const MAX_DATES = 2000;
  const WEEK = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];
  const SHORT = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
  const LONG = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
  const LAST_DAY = 2932896; // 9999-12-31
  const FIELDS = [
    'event' => ['title', 'start', 'end', 'timeZone', 'status', 'venue', 'category', 'group', 'page', 'description', 'repeats', 'skip', 'cancelledOn'],
    'venue' => ['name', 'room', 'address', 'mapUrl'],
  ];
  private static function text($v) { return is_string($v) || is_int($v) || is_float($v) ? trim((string) $v) : ''; }
  private static function bad($status, $error) { return ['status' => $status, 'body' => ['error' => $error]]; }

  // ---- times: said in a zone ("2027-01-15 18:00"), kept as UTC ISO date-times; an all-day event keeps plain dates ----
  // named zones only: PHP also knows offsets and abbreviations, which name no place's clock changes
  private static function zone($name) {
    if (!preg_match('/^(UTC|[A-Za-z_]+(\/[A-Za-z0-9_+-]+)+)$/D', $name)) { return null; }
    try { return new \DateTimeZone($name); } catch (\Throwable $e) { return null; }
  }
  private static function isDate($s) {
    return is_string($s) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
  }
  private static function iso($seconds) { return gmdate('Y-m-d\TH:i:s', $seconds) . '.000Z'; }
  private static function seconds($iso) { return (new \DateTimeImmutable($iso, new \DateTimeZone('UTC')))->getTimestamp(); }
  /** What was written for a time: null for nothing, false for something that is no time, a date, or a UTC date-time. */
  private static function when($value, $zone) {
    $s = self::text($value);
    if ($s === '') { return null; }
    if (self::isDate($s)) { return $s; }
    if (!preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})?$/D', $s, $m)) { return false; }
    $sec = ($m[4] ?? '') === '' ? '00' : $m[4];
    if (!self::isDate($m[1]) || (int) $m[2] > 23 || (int) $m[3] > 59 || (int) $sec > 59) { return false; }
    $utc = self::seconds("{$m[1]}T{$m[2]}:{$m[3]}:{$sec}Z");
    $at = $utc;
    $offset = $m[5] ?? '';
    if ($offset !== '' && $offset !== 'Z') {
      $at = $utc - ($offset[0] === '-' ? -1 : 1) * ((int) substr($offset, 1, 2) * 60 + (int) substr($offset, 4)) * 60;
    } elseif ($offset === '') {
      // the zone's offset at that moment: twice, because the first guess may fall on the other side of a clock change
      $z = self::zone($zone);
      for ($i = 0; $i < 2; $i++) { $at = $utc - $z->getOffset(new \DateTimeImmutable("@$at")); }
    }
    return self::iso($at);
  }
  private static function nextDay($date) { return gmdate('Y-m-d', self::seconds("{$date}T00:00:00Z") + self::DAY); }
  private static function startsAt($e) { return self::seconds(self::isDate($e['start']) ? self::when("{$e['start']} 00:00", $e['timeZone']) : $e['start']); }
  /** When it is over: its end, the end of its last day, or its start when no end is known. */
  private static function endsAt($e) {
    $last = ($e['end'] ?? '') !== '' ? $e['end'] : $e['start'];
    return self::seconds(self::isDate($e['start']) ? self::when(self::nextDay($last) . ' 00:00', $e['timeZone']) : $last);
  }
  private static function said($t, $zone) {
    if (!$t || self::isDate($t)) { return (string) $t; }
    return (new \DateTimeImmutable($t))->setTimezone(self::zone($zone))->format('Y-m-d H:i');
  }
  private static function zoneOf($ctx) { $z = self::text($ctx->settings['timeZone'] ?? ''); return self::zone($z) ? $z : 'UTC'; }
  private static function now($ctx) { return intdiv((int) $ctx->now(), 1000); }
  private static function newId($ctx, $kind) { return $kind . '-' . base_convert((string) (int) $ctx->now(), 10, 36) . '-' . bin2hex(random_bytes(6)); }

  // ---- repeating events: kept as an iCalendar rule (RFC 5545), counted in the days of the event's own zone ----
  private static function floorDiv($a, $b) { return (int) floor($a / $b); }
  private static function dayNo($date) { return self::floorDiv(self::seconds("{$date}T00:00:00Z"), self::DAY); }
  private static function dateOf($n) { return gmdate('Y-m-d', $n * self::DAY); }
  private static function weekday($n) { return ((($n + 3) % 7) + 7) % 7; } // 0 is Monday
  private static function monthNo($date) { return (int) substr($date, 0, 4) * 12 + (int) substr($date, 5, 2) - 1; }
  private static function monthStart($m) { return self::dayNo(sprintf('%04d-%02d-01', self::floorDiv($m, 12), $m % 12 + 1)); }
  /** Which one of its weekday in the month a day is: 1 to 5. */
  private static function nth($date) { return (int) ceil((int) substr($date, 8) / 7); }
  /** A kept rule ("FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE;UNTIL=20270501") in parts. */
  private static function parts($rule) {
    $p = [];
    foreach (explode(';', $rule) as $x) { $kv = explode('=', $x); $p[$kv[0]] = $kv[1] ?? ''; }
    $u = $p['UNTIL'] ?? '';
    return ['freq' => $p['FREQ'], 'every' => (int) ($p['INTERVAL'] ?? 1), 'byday' => ($p['BYDAY'] ?? '') !== '' ? explode(',', $p['BYDAY']) : [], 'until' => $u !== '' ? substr($u, 0, 4) . '-' . substr($u, 4, 2) . '-' . substr($u, 6, 2) : ''];
  }
  /** The days (as day numbers) a rule names from one day to another, first being the event's own first day. */
  private static function daysOf($rule, $first, $from, $to, $max = self::MAX_DATES) {
    $r = self::parts($rule);
    $start = self::dayNo($first);
    $low = max($start, $from);
    $high = min($to, $r['until'] !== '' ? self::dayNo($r['until']) : self::LAST_DAY, self::LAST_DAY);
    $out = [];
    $add = function ($n) use (&$out, $low, $high, $max) { if ($n >= $low && $n <= $high && count($out) < $max) { $out[] = $n; } };
    if ($r['freq'] === 'DAILY') {
      for ($n = $start + (int) ceil(($low - $start) / $r['every']) * $r['every']; $n <= $high && count($out) < $max; $n += $r['every']) { $add($n); }
    } elseif ($r['freq'] === 'WEEKLY') {
      $days = $r['byday'] ? array_map(function ($d) { return (int) array_search($d, self::WEEK, true); }, $r['byday']) : [self::weekday($start)];
      $step = 7 * $r['every'];
      $monday = $start - self::weekday($start);
      for ($n = $monday + self::floorDiv($low - $monday, $step) * $step; $n <= $high && count($out) < $max; $n += $step) { foreach ($days as $d) { $add($n + $d); } }
    } else {
      $step = $r['freq'] === 'YEARLY' ? 12 * $r['every'] : $r['every'];
      $month = self::monthNo($first);
      $which = $r['byday'] && preg_match('/^(-?\d)([A-Z]{2})$/D', $r['byday'][0], $w) ? $w : null;
      $weekdayAt = $which ? (int) array_search($which[2], self::WEEK, true) : 0;
      for ($m = $month + max(0, self::floorDiv(self::monthNo(self::dateOf($low)) - $month, $step)) * $step; $m < 120000 && self::monthStart($m) <= $high && count($out) < $max; $m += $step) {
        $one = self::monthStart($m);
        $next = $m + 1 < 120000 ? self::monthStart($m + 1) : self::LAST_DAY + 1;
        if ($which && $which[1] === '-1') {
          $n = $next - 1 - ((self::weekday($next - 1) - $weekdayAt + 7) % 7);
        } elseif ($which) {
          $n = $one + (($weekdayAt - self::weekday($one) + 7) % 7) + ((int) $which[1] - 1) * 7;
        } else {
          $n = $one + (int) substr($first, 8) - 1;
        }
        // a month without that day (the 31st, a fifth Friday) is passed over
        if ($n < $next) { $add($n); }
      }
    }
    return $out;
  }
  /** A rule as it is kept, or a message. A rule here always names the event's own first day, so the two can't disagree. */
  private static function ruleOf($value, $start, $zone) {
    $s = preg_replace('/^RRULE:/', '', strtoupper(self::text($value)));
    if ($s === '') { return ['rule' => '']; }
    $p = [];
    foreach (array_filter(explode(';', $s), function ($x) { return $x !== ''; }) as $x) {
      $at = strpos($x, '=');
      if (!$at || isset($p[substr($x, 0, $at)])) { return ['message' => 'Write how it repeats like FREQ=WEEKLY;BYDAY=MO,WE;UNTIL=20270501']; }
      $p[substr($x, 0, $at)] = substr($x, $at + 1);
    }
    $first = substr(self::said($start, $zone), 0, 10);
    $day = self::weekday(self::dayNo($first));
    $freq = $p['FREQ'] ?? '';
    if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) { return ['message' => 'An event repeats DAILY, WEEKLY, MONTHLY or YEARLY']; }
    if (isset($p['INTERVAL']) && !preg_match('/^0*[1-9]\d?$/D', $p['INTERVAL'])) { return ['message' => 'An event repeats every 1 to 99 days, weeks, months or years']; }
    $every = (int) ($p['INTERVAL'] ?? 1);
    $byday = ($p['BYDAY'] ?? '') !== '' ? explode(',', $p['BYDAY']) : [];
    if ($freq === 'WEEKLY') {
      if (array_diff($byday, self::WEEK)) { return ['message' => 'Days are MO, TU, WE, TH, FR, SA and SU']; }
      $byday = array_values(array_intersect(self::WEEK, $byday));
      if ($byday && !in_array(self::WEEK[$day], $byday, true)) { return ['message' => 'The first date is a ' . self::LONG[$day] . ': add ' . self::SHORT[$day] . ' to its days, or start on one of them']; }
      // its own weekday only: the rule then follows the event when it moves to another day
      if (count($byday) === 1) { $byday = []; }
    } elseif ($freq === 'MONTHLY' && $byday) {
      if (count($byday) !== 1 || !preg_match('/^\+?(-1|[1-5])([A-Z]{2})$/D', $byday[0], $m) || !in_array($m[2], self::WEEK, true)) { return ['message' => 'A monthly event has one weekday, such as 2TU for the second Tuesday or -1FR for the last Friday']; }
      $byday = [$m[1] . $m[2]];
      if ($m[2] !== self::WEEK[$day] || ($m[1] === '-1' ? self::dayNo($first) + 7 < self::monthStart(self::monthNo($first) + 1) : (int) $m[1] !== self::nth($first))) { return ['message' => "The first date, $first, is not one of the days it repeats on"]; }
    } elseif ($byday) {
      return ['message' => 'Days go with an event that repeats weekly or monthly'];
    }
    // what only says again what the first date says is let go; anything else would be lost, so it is refused
    $number = function ($k) use ($p) { return preg_match('/^\d{1,2}$/D', $p[$k] ?? '') ? (int) $p[$k] : -1; };
    $sameAsFirst = [
      'BYMONTHDAY' => in_array($freq, ['MONTHLY', 'YEARLY'], true) && !$byday && $number('BYMONTHDAY') === (int) substr($first, 8),
      'BYMONTH' => $freq === 'YEARLY' && $number('BYMONTH') === (int) substr($first, 5, 2),
      'WKST' => ($p['WKST'] ?? '') === 'MO' || $freq !== 'WEEKLY' || $every === 1 || !$byday,
    ];
    foreach (array_keys($p) as $k) {
      $k = (string) $k;
      if (!in_array($k, ['FREQ', 'INTERVAL', 'BYDAY', 'UNTIL', 'COUNT'], true) && empty($sameAsFirst[$k])) { return ['message' => "An event can't repeat by " . mb_substr($k, 0, 20, 'UTF-8') . ' here']; }
    }
    $rule = function ($until) use ($freq, $every, $byday) {
      return "FREQ=$freq" . ($every > 1 ? ";INTERVAL=$every" : '') . ($byday ? ';BYDAY=' . implode(',', $byday) : '') . ($until !== '' ? ';UNTIL=' . str_replace('-', '', $until) : '');
    };
    $until = '';
    if (isset($p['UNTIL'], $p['COUNT'])) { return ['message' => 'Give a last date or a number of times, not both']; }
    if (isset($p['UNTIL'])) {
      $last = false;
      if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})(?:T(\d{2}):?(\d{2}):?(\d{2})(Z?))?$/D', $p['UNTIL'], $m)) {
        $last = self::when("{$m[1]}-{$m[2]}-{$m[3]}" . (isset($m[4]) ? " {$m[4]}:{$m[5]}:{$m[6]}" . ($m[7] ?? '') : ''), $zone);
      }
      if (!$last) { return ['message' => 'Write the last date like 2027-05-01']; }
      $until = substr(self::said($last, $zone), 0, 10);
      // a last moment earlier in the day than the event: the day before is the last one
      if (!self::isDate($last) && !self::isDate($start) && strcmp((string) self::when($until . ' ' . substr(self::said($start, $zone), 11), $zone), $last) > 0) { $until = self::dateOf(self::dayNo($until) - 1); }
      if (strcmp($until, $first) < 0) { return ['message' => 'The last date is before the first']; }
    }
    if (isset($p['COUNT'])) {
      if (!preg_match('/^0*[1-9]\d{0,2}$/D', $p['COUNT'])) { return ['message' => 'A number of times is 1 to 999']; }
      // kept as the last date, so there is one way to say when it ends
      $all = self::daysOf($rule(''), $first, 0, self::LAST_DAY, (int) $p['COUNT']);
      $until = self::dateOf(end($all));
    }
    return ['rule' => $rule($until)];
  }
  /** Dates written one after another, in order, once each; null when one of them is no date. */
  private static function datesOf($value) {
    $all = preg_split('/[ \t\r\n,;]+/', self::text($value), -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($all) || count($all) > 500) { return null; }
    foreach ($all as $d) { if (!self::isDate($d)) { return null; } }
    $all = array_values(array_unique($all));
    sort($all, SORT_STRING);
    return $all;
  }
  /** Each time an event happens between two moments, as the event with that time. An event that does not repeat is itself. */
  private static function times($e, $from, $to) {
    if (($e['repeats'] ?? '') === '') { return [$e]; }
    $zone = $e['timeZone'];
    $start = self::said($e['start'], $zone);
    $end = self::said($e['end'], $zone);
    $first = self::dayNo(substr($start, 0, 10));
    $long = $end !== '' ? self::dayNo(substr($end, 0, 10)) - $first : 0;
    $skip = self::datesOf($e['skip']) ?: [];
    $off = self::datesOf($e['cancelledOn']) ?: [];
    $at = function ($n, $written) use ($zone) {
      $d = self::dateOf(min($n, self::LAST_DAY));
      return strlen($written) > 10 ? self::when($d . ' ' . substr($written, 11), $zone) : $d;
    };
    $out = [];
    // a day wider on each side: a zone's day is not UTC's
    foreach (self::daysOf($e['repeats'], substr($start, 0, 10), self::floorDiv($from, self::DAY) - $long - 2, self::floorDiv($to, self::DAY) + 1) as $n) {
      $date = self::dateOf($n);
      if (in_array($date, $skip, true)) { continue; }
      $s = $n === $first ? $e['start'] : $at($n, $start);
      $f = $end === '' ? '' : ($n === $first ? $e['end'] : $at($n + $long, $end));
      // clocks going forward can push a start past its end
      if ($f !== '' && strcmp($f, $s) < 0) { $f = $s; }
      $out[] = array_merge($e, ['start' => $s, 'end' => $f, 'occurrence' => $date, 'status' => in_array($date, $off, true) ? 'cancelled' : $e['status']]);
    }
    return $out;
  }
  private static function byTime($a, $b) { return self::startsAt($a) <=> self::startsAt($b) ?: strcmp($a['title'], $b['title']) ?: strcmp($a['uuid'], $b['uuid']); }
  /** Everything not over by from, and starting before to when there is one, each time of a repeating event on its own. */
  private static function between($events, $from, $to = 0, $today = null) {
    $out = [];
    foreach ($events as $e) {
      foreach (self::times($e, $from, $to ?: max($today ?? $from, self::startsAt($e)) + self::AHEAD_DAYS * self::DAY) as $x) {
        if (self::endsAt($x) >= $from && (!$to || self::startsAt($x) < $to)) { $out[] = $x; }
      }
    }
    usort($out, [self::class, 'byTime']);
    return $out;
  }
  /** How it repeats, in words. */
  private static function repeatWords($e) {
    if ($e['repeats'] === '') { return ''; }
    $r = self::parts($e['repeats']);
    $unit = ['DAILY' => 'day', 'WEEKLY' => 'week', 'MONTHLY' => 'month', 'YEARLY' => 'year'][$r['freq']];
    $day = function ($d, $names) { return $names[(int) array_search(substr($d, -2), self::WEEK, true)]; };
    $days = implode(', ', array_map(function ($d) use ($r, $day) {
      return $r['freq'] === 'WEEKLY' ? $day($d, self::SHORT) : 'the ' . ['-1' => 'last', '1' => 'first', '2' => 'second', '3' => 'third', '4' => 'fourth', '5' => 'fifth'][substr($d, 0, -2)] . ' ' . $day($d, self::LONG);
    }, $r['byday']));
    return 'Every ' . ($r['every'] > 1 ? "{$r['every']} {$unit}s" : $unit) . ($days !== '' ? " on $days" : '') . ($r['until'] !== '' ? " until {$r['until']}" : '');
  }
  /** Dates named under "not on" or "cancelled on" that it does not happen on anyway, so a slip is noticed. */
  private static function strayDates($e) {
    if (($e['repeats'] ?? '') === '') { return []; }
    $first = substr(self::said($e['start'], $e['timeZone']), 0, 10);
    $all = array_unique(array_merge(self::datesOf($e['skip'] ?? '') ?: [], self::datesOf($e['cancelledOn'] ?? '') ?: []));
    $stray = array_values(array_filter($all, function ($d) use ($e, $first) { return !self::daysOf($e['repeats'], $first, self::dayNo($d), self::dayNo($d)); }));
    sort($stray, SORT_STRING);
    return $stray;
  }

  /** Events in time order with their venue in place of its uuid. */
  private function views($ctx) {
    $venues = [];
    foreach ($ctx->entities->list('venue') as $v) { $venues[$v['uuid']] = $v; }
    $list = array_map(function ($e) use ($venues) { return self::view($e, $venues); }, array_values($ctx->entities->list('event')));
    usort($list, [self::class, 'byTime']);
    return $list;
  }
  private static function view($e, $venues) {
    $v = $venues[$e['venue'] ?? ''] ?? null;
    return [
      'uuid' => $e['uuid'], 'title' => $e['title'], 'start' => $e['start'], 'end' => $e['end'] ?? '', 'allDay' => self::isDate($e['start']), 'timeZone' => $e['timeZone'], 'status' => $e['status'],
      'venue' => $v ? ['uuid' => $v['uuid'], 'name' => $v['name'], 'room' => $v['room'] ?? '', 'address' => $v['address'] ?? '', 'mapUrl' => $v['mapUrl'] ?? ''] : null,
      'category' => $e['category'] ?? '', 'group' => $e['group'] ?? '', 'page' => $e['page'] ?? '', 'description' => $e['description'] ?? '', 'sequence' => $e['sequence'] ?? 0, 'updated' => $e['updated'],
      'repeats' => $e['repeats'] ?? '', 'skip' => $e['skip'] ?? '', 'cancelledOn' => $e['cancelledOn'] ?? '', 'occurrence' => '',
    ];
  }
  private static function joined($parts) { return implode(', ', array_filter($parts, function ($x) { return $x !== '' && $x !== null; })); }
  private static function venueName($v) { return self::joined([$v['name'], $v['room'] ?? '']); }

  // ---- iCalendar (RFC 5545) ----
  private static function icsText($s) {
    return preg_replace('/\r\n|\r|\n/', '\\n', strtr((string) $s, ['\\' => '\\\\', ';' => '\\;', ',' => '\\,']));
  }
  /** A line is at most 75 bytes; a longer one goes on after a space, never cut inside a character. */
  private static function fold($line) {
    $out = '';
    $bytes = 0;
    foreach (mb_str_split($line, 1, 'UTF-8') as $ch) {
      $n = strlen($ch);
      if ($bytes + $n > 75) { $out .= "\r\n "; $bytes = 1; }
      $out .= $ch;
      $bytes += $n;
    }
    return $out;
  }
  private static function icsTime($iso) { return str_replace(['-', ':'], '', preg_replace('/\.\d+Z$/', 'Z', $iso)); }
  /**
   * One calendar. A repeating event is written out date by date, each with an id of its own, instead of as a rule: the
   * apps differ on rules, exceptions and clock changes, and all of them read a plain event the same way.
   */
  private static function calendar($events, $name, $host, $links) {
    $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//HAXcms//Events//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'X-WR-CALNAME:' . self::icsText($name), 'REFRESH-INTERVAL;VALUE=DURATION:PT6H', 'X-PUBLISHED-TTL:PT6H'];
    foreach ($events as $e) {
      array_push($lines, 'BEGIN:VEVENT', 'UID:' . self::icsText($e['uuid']) . ($e['occurrence'] !== '' ? '-' . str_replace('-', '', $e['occurrence']) : '') . "@$host", 'DTSTAMP:' . self::icsTime($e['updated']), "SEQUENCE:{$e['sequence']}");
      if ($e['allDay']) {
        array_push($lines, 'DTSTART;VALUE=DATE:' . str_replace('-', '', $e['start']), 'DTEND;VALUE=DATE:' . str_replace('-', '', self::nextDay($e['end'] !== '' ? $e['end'] : $e['start'])));
      } else {
        $lines[] = 'DTSTART:' . self::icsTime($e['start']);
        if ($e['end'] !== '') { $lines[] = 'DTEND:' . self::icsTime($e['end']); }
      }
      $lines[] = 'SUMMARY:' . self::icsText($e['status'] === 'postponed' ? "Postponed: {$e['title']}" : $e['title']);
      // iCalendar has no "postponed": tentative is its nearest
      $lines[] = 'STATUS:' . (['scheduled' => 'CONFIRMED', 'cancelled' => 'CANCELLED'][$e['status']] ?? 'TENTATIVE');
      if ($e['venue']) { $lines[] = 'LOCATION:' . self::icsText(self::joined([$e['venue']['name'], $e['venue']['room'], $e['venue']['address']])); }
      if ($e['description'] !== '') { $lines[] = 'DESCRIPTION:' . self::icsText($e['description']); }
      if ($e['category'] !== '') { $lines[] = 'CATEGORIES:' . self::icsText($e['category']); }
      if (isset($links[$e['page']])) { $lines[] = "URL:{$links[$e['page']]}"; }
      $lines[] = 'END:VEVENT';
    }
    array_push($lines, 'END:VCALENDAR', '');
    return implode("\r\n", array_map([self::class, 'fold'], $lines));
  }

  /** A name as part of a file name, with a short hash when it lost something on the way or another name has the plain one. */
  private static function slug($name, $hashed = false) {
    $low = strtr($name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    $s = preg_replace('/-$/D', '', substr(preg_replace('/^-|-$/D', '', preg_replace('/[^a-z0-9]+/', '-', $low)), 0, 40));
    if (!$hashed && $s === str_replace(' ', '-', $low)) { return $s; }
    return ($s !== '' ? "$s-" : '') . hash('fnv1a32', $name);
  }

  /** Pages a visitor can open, as id => address. A link to any other would give away a page that is not published. */
  private function pageLinks($ctx) {
    $out = [];
    foreach ($ctx->entities->list('page', ['listed' => true]) as $p) {
      $slug = ($p['slug'] ?? '') !== '' ? $p['slug'] : $p['id'];
      $out[$p['id']] = $ctx->site['url'] . ltrim((string) $slug, '/');
    }
    return $out;
  }

  private static function json($v) { return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE); }

  /** Write events.json and every calendar. Called after each change and on a rebuild, so they never lag behind. */
  private function writeFiles($ctx) {
    // an import writes them once, after everything it adds. The transaction says so too, for a hook run in another process
    if (isset(self::$importing[(string) $ctx->site['id']]) || ($ctx->transaction['origin'] ?? '') === 'eventsImport') { return; }
    $since = self::now($ctx) - self::KEEP_PAST_DAYS * self::DAY;
    $written = $this->views($ctx);
    $events = self::between($written, $since, 0, self::now($ctx));
    $site = $ctx->entities->get('site') ?: [];
    $title = self::text($site['title'] ?? '') ?: 'Events';
    $links = $this->pageLinks($ctx);
    $host = (string) $ctx->site['id'];
    $feeds = [];
    $before = $ctx->storage->read('feeds');
    $before = is_array($before) ? $before : [];
    foreach (['group', 'category'] as $kind) {
      $names = array_values(array_unique(array_filter(array_column($events, $kind), function ($x) { return $x !== ''; })));
      sort($names, SORT_STRING);
      foreach ($names as $name) {
        // an address people subscribed to never changes, and never becomes another group's
        $had = null;
        foreach ($before as $f) { if ($f['kind'] === $kind && $f['name'] === $name) { $had = $f; break; } }
        $plain = "events-$kind-" . self::slug($name) . '.ics';
        $taken = in_array($plain, array_column(array_merge($before, $feeds), 'file'), true);
        $feeds[] = $had ?: ['kind' => $kind, 'name' => $name, 'file' => $taken ? "events-$kind-" . self::slug($name, true) . '.ics' : $plain];
      }
    }
    $files = array_column($feeds, 'file');
    $all = $feeds;
    foreach ($before as $f) { if (!in_array($f['file'], $files, true)) { $all[] = $f; } }
    if (self::json($all) !== self::json($before)) { $ctx->storage->write('feeds', $all); }
    // a calendar is read away from the site: a link in it is a whole address, or left out
    $whole = ($ctx->site['hasUrl'] ?? true) ? $links : [];
    $ctx->files->writeManaged('events.ics', self::calendar($events, $title, $host, $whole));
    foreach ($all as $f) {
      $some = array_filter($events, function ($e) use ($f) { return $e[$f['kind']] === $f['name']; });
      $ctx->files->writeManaged($f['file'], self::calendar($some, "$title: {$f['name']}", $host, $whole));
    }
    $base = strlen($ctx->site['url']);
    $times = [];
    foreach ($events as $e) { $times[$e['uuid']][] = ['occurrence' => $e['occurrence'], 'start' => $e['start'], 'end' => $e['end'], 'status' => $e['status']]; }
    $shown = array_values(array_filter($written, function ($e) use ($times) { return isset($times[$e['uuid']]); }));
    $ctx->files->writeManaged('events.json', self::json([
      'timeZone' => self::zoneOf($ctx),
      'feeds' => array_merge([['kind' => 'all', 'name' => '', 'file' => 'events.ics']], $feeds),
      'events' => array_map(function ($e) use ($links, $base, $times) { return $e + ['link' => isset($links[$e['page']]) ? substr($links[$e['page']], $base) : ''] + ($e['repeats'] !== '' ? ['times' => $times[$e['uuid']]] : []); }, $shown),
    ]));
  }

  /** One event or venue as it will be kept, or a message saying what is wrong. The rules every writer is held to. */
  private function checked($ctx, $kind, $r, $previous) {
    $limit = function ($k, $max) use ($r) { return mb_substr(self::text($r[$k] ?? ''), 0, $max, 'UTF-8'); };
    if ($kind === 'venue') {
      $v = ['uuid' => (string) $r['uuid'], 'name' => $limit('name', 200), 'room' => $limit('room', 100), 'address' => $limit('address', 300), 'mapUrl' => $limit('mapUrl', 1000)];
      if ($v['name'] === '') { return ['message' => 'Give the venue a name']; }
      if ($v['mapUrl'] !== '' && !preg_match('/^https?:\/\/[^\s"\'<>]+$/iD', $v['mapUrl'])) { return ['message' => 'A map link starts with http:// or https://']; }
      $same = function ($x) { return mb_strtolower($x['name'] . '|' . ($x['room'] ?? ''), 'UTF-8'); };
      foreach ($ctx->entities->list('venue') as $x) {
        if ($x['uuid'] !== $v['uuid'] && $same($x) === $same($v)) { return ['message' => 'That venue is already there', 'status' => 409]; }
      }
      return ['record' => $v];
    }
    $zone = self::text($r['timeZone'] ?? '') ?: self::zoneOf($ctx);
    if (!self::zone($zone)) { return ['message' => '"' . mb_substr($zone, 0, 60, 'UTF-8') . '" is not a time zone; use one like America/New_York']; }
    $start = self::when($r['start'] ?? '', $zone);
    $end = self::when($r['end'] ?? '', $zone);
    if (self::text($r['title'] ?? '') === '') { return ['message' => 'Give the event a title']; }
    if (!$start) { return ['message' => 'Write the start like 2027-01-15 18:00, or 2027-01-15 for an all-day event']; }
    if ($end === false) { return ['message' => 'Write the end like 2027-01-15 20:00, or leave it empty']; }
    if ($end && self::isDate($end) !== self::isDate($start)) { return ['message' => 'Write the start and the end the same way, both with a time or both without']; }
    if ($end && strcmp($end, $start) < 0) { return ['message' => 'The end is before the start']; }
    $status = self::text($r['status'] ?? '') ?: 'scheduled';
    if (!in_array($status, self::STATUSES, true)) { return ['message' => 'A status is one of ' . implode(', ', self::STATUSES)]; }
    $venue = self::text($r['venue'] ?? '');
    if ($venue !== '' && !$ctx->entities->get('venue', $venue)) { return ['message' => "That venue is not one of this site's"]; }
    $page = self::text($r['page'] ?? '');
    // a page deleted since is no reason to refuse another change
    if ($page !== '' && $page !== ($previous['page'] ?? '') && !$ctx->entities->get('page', $page)) { return ['message' => "That page is not one of this site's"]; }
    $rule = self::ruleOf($r['repeats'] ?? '', $start, $zone);
    if (isset($rule['message'])) { return $rule; }
    $skip = self::datesOf($r['skip'] ?? '');
    $cancelledOn = self::datesOf($r['cancelledOn'] ?? '');
    if ($skip === null || $cancelledOn === null) { return ['message' => 'Write dates like 2027-02-12, 2027-02-19']; }
    return ['record' => [
      'uuid' => (string) $r['uuid'], 'title' => $limit('title', 200), 'start' => $start, 'end' => $end ?: '', 'timeZone' => $zone, 'status' => $status, 'venue' => $venue, 'category' => $limit('category', 100), 'group' => $limit('group', 100), 'page' => $page,
      'description' => $limit('description', 5000), 'repeats' => $rule['rule'], 'skip' => $rule['rule'] !== '' ? implode(', ', $skip) : '', 'cancelledOn' => $rule['rule'] !== '' ? implode(', ', $cancelledOn) : '', 'sequence' => $previous ? (int) ($previous['sequence'] ?? 0) + 1 : 0, 'updated' => self::iso(self::now($ctx)),
    ]];
  }
  private function guard($ctx) {
    $c = $this->checked($ctx, $ctx->entityType, $ctx->subject, $ctx->previous ?? null);
    return $c['record'] ?? $ctx->veto($c['message'], $c['status'] ?? 422);
  }
  private static function save($ctx, $kind, $record) {
    $r = $ctx->entities->save($kind, $record);
    return !empty($r['veto']) ? self::bad($r['veto']['status'] ?? 422, $r['veto']['message']) : $r['record'];
  }
  /** save() for a list: what it would answer for each, in order, with the file the kind is kept in written once. */
  private static function saveAll($ctx, $kind, $records) {
    if (!$records) { return []; }
    // a HAXcms from before saveMany saves them one by one
    if (!method_exists($ctx->entities, 'saveMany')) { return array_map(function ($record) use ($ctx, $kind) { return self::save($ctx, $kind, $record); }, $records); }
    return array_map(function ($r) { return !empty($r['veto']) ? self::bad($r['veto']['status'] ?? 422, $r['veto']['message']) : $r['record']; }, $ctx->entities->saveMany($kind, $records));
  }
  private static function picked($kind, $body) {
    $out = [];
    foreach (self::FIELDS[$kind] as $k) { if (isset($body[$k])) { $out[$k] = self::text($body[$k]); } }
    return $out;
  }
  private function create($ctx, $kind, $body) {
    // start and title are asked for in the hook's words, so an empty one is passed on
    $base = $kind === 'event' ? ['title' => '', 'start' => ''] : ['name' => ''];
    return self::save($ctx, $kind, array_merge(['uuid' => self::newId($ctx, $kind)], $base, self::picked($kind, $body)));
  }
  private function update($ctx, $kind, $id, $body) {
    $now = $ctx->entities->get($kind, (string) $id);
    if (!$now) { return self::bad(404, "No such $kind"); }
    return self::save($ctx, $kind, array_merge($now, self::picked($kind, $body)));
  }
  private function remove($ctx, $kind, $id) {
    if (!$ctx->entities->get($kind, (string) $id)) { return self::bad(404, "No such $kind"); }
    $r = $ctx->entities->delete($kind, (string) $id);
    return is_array($r) && !empty($r['veto']) ? self::bad($r['veto']['status'] ?? 409, $r['veto']['message']) : ['deleted' => true];
  }
  /** Cancel an event, or one date of one that repeats. */
  private function cancel($ctx, $id, $date) {
    if ($date === '') { return $this->update($ctx, 'event', $id, ['status' => 'cancelled']); }
    $e = $ctx->entities->get('event', (string) $id);
    if (!$e) { return self::bad(404, 'No such event'); }
    $one = array_merge($e, ['cancelledOn' => $date]);
    if (!self::isDate($date) || ($e['repeats'] ?? '') === '' || in_array($date, self::strayDates($one), true) || in_array($date, self::datesOf($e['skip'] ?? '') ?: [], true)) { return self::bad(422, 'It does not happen on ' . mb_substr($date, 0, 40, 'UTF-8')); }
    return $this->update($ctx, 'event', $id, ['cancelledOn' => ($e['cancelledOn'] ?? '') . " $date"]);
  }
  /** The form's fields about repeating as a rule, or a message. The rule itself is checked where every writer's is. */
  private static function formRule($f, $zone) {
    $freq = self::text($f['freq']);
    $start = self::when($f['start'] ?? '', $zone);
    // without a start there is nothing to repeat from, which the event's own check says
    if ($freq === '' || !$start) { return ['rule' => '']; }
    $every = self::text($f['every'] ?? '');
    if ($every === '') { $every = '1'; }
    if (!preg_match('/^\d{1,2}$/D', $every) || (int) $every < 1) { return ['message' => 'Repeat every 1 to 99']; }
    $first = substr(self::said($start, $zone), 0, 10);
    $own = self::WEEK[self::weekday(self::dayNo($first))];
    $named = [];
    foreach (preg_split('/[ \t\r\n,;]+/', self::text($f['days'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $d) {
      $found = array_keys(array_filter(self::LONG, function ($l) use ($d) { return strlen($d) > 1 && strncasecmp($l, $d, strlen($d)) === 0; }));
      if (!$found) { return ['message' => 'Write the days like Mon, Wed']; }
      $named[] = self::WEEK[$found[0]];
    }
    if ($named && $freq !== 'WEEKLY') { return ['message' => 'Days go with every week; leave them empty otherwise']; }
    $until = self::text($f['until'] ?? '');
    if ($until !== '' && !self::isDate($until)) { return ['message' => 'Write the last date like 2027-05-01']; }
    $byday = ['WEEKLY' => implode(',', $named), 'MONTHLYDAY' => self::nth($first) . $own, 'MONTHLYLAST' => "-1$own"][$freq] ?? '';
    return ['rule' => 'FREQ=' . (strncmp($freq, 'MONTHLY', 7) === 0 ? 'MONTHLY' : $freq) . ";INTERVAL=$every" . ($byday !== '' ? ";BYDAY=$byday" : '') . ($until !== '' ? ";UNTIL=$until" : '')];
  }
  /**
   * What an agent over MCP may write. Nobody is asked before each call there, so it adds and changes, and never takes
   * an event or one of its dates away: how it repeats, its status and its dates off are a person's once it exists.
   */
  const AGENT_ADDS = ['title', 'start', 'end', 'timeZone', 'venue', 'category', 'group', 'page', 'description', 'repeats', 'skip'];
  const AGENT_CHANGES = ['title', 'start', 'end', 'timeZone', 'venue', 'category', 'group', 'page', 'description'];
  private static function forAgent($body, $may) {
    $b = json_decode(json_encode($body ?? []), true);
    $b = is_array($b) ? $b : [];
    $no = array_values(array_filter(array_map('strval', array_keys($b)), function ($k) use ($may) { return !in_array($k, $may, true) && !($k === 'tentative' && $may === self::AGENT_ADDS); }));
    sort($no, SORT_STRING);
    if ($no) {
      $said = implode(', ', array_map(function ($k) { return mb_substr($k, 0, 40, 'UTF-8'); }, array_slice($no, 0, 5)));
      return ['refused' => self::bad(422, "Agents can't set $said. Cancelling an event, taking dates away and deleting are done by a person, on the Events screen")];
    }
    return ['body' => array_intersect_key($b, array_flip($may)), 'tentative' => ($b['tentative'] ?? null) === true];
  }
  /** A kept rule as the form's fields. */
  private static function ruleForm($rule) {
    if ($rule === '') { return ['freq' => '', 'every' => 1, 'days' => '', 'until' => '']; }
    $r = self::parts($rule);
    $freq = $r['freq'] === 'MONTHLY' && $r['byday'] ? (strncmp($r['byday'][0], '-1', 2) === 0 ? 'MONTHLYLAST' : 'MONTHLYDAY') : $r['freq'];
    $days = $r['freq'] === 'WEEKLY' ? implode(', ', array_map(function ($d) { return self::SHORT[(int) array_search($d, self::WEEK, true)]; }, $r['byday'])) : '';
    return ['freq' => $freq, 'every' => $r['every'], 'days' => $days, 'until' => $r['until']];
  }
  /** "event:<uuid>" and "venue:<uuid>": how the screen names its rows. */
  private static function rowOf($v) { return preg_match('/^(event|venue):(.+)$/D', self::text($v), $m) ? ['kind' => $m[1], 'id' => $m[2]] : null; }
  private static function idsOf($req) {
    $ids = $req['body']['ids'] ?? [];
    return array_values(array_filter(array_map([self::class, 'rowOf'], is_array($ids) ? $ids : [])));
  }
  /** A stored record has a status of its own ("scheduled"), so it is wrapped; a refusal goes out as it is. */
  private static function answer($r) { return isset($r['body']) && is_int($r['status'] ?? null) ? $r : ['status' => 200, 'body' => $r]; }

  // ---- importing: the file waits in a private store, is read again for every view of the review, and nothing is an event until it is accepted ----
  private static $importing = [];
  const SHOWN = 60;
  const LABELS = ['new' => 'New', 'update' => 'Update', 'same' => 'No change', 'out' => 'Left out', 'error' => "Can't be added"];
  const CHANGES = ['title' => 'title', 'start' => 'start', 'end' => 'end', 'timeZone' => 'time zone', 'status' => 'status', 'venue' => 'venue', 'group' => 'group', 'category' => 'category', 'description' => 'description', 'repeats' => 'how it repeats', 'skip' => 'dates left out', 'cancelledOn' => 'dates cancelled'];
  private static function counted($n, $one) { return $n . ' ' . ($n === 1 ? $one : "{$one}s"); }
  private static function helpers() {
    return [
      'isDate' => function ($s) { return self::isDate($s); },
      'known' => function ($z) { return self::zone($z) !== null; },
      'when' => function ($v, $z) { return self::when($v, $z); },
      'said' => function ($t, $z) { return self::said($t, $z); },
      'ruleOf' => function ($v, $s, $z) { return self::ruleOf($v, $s, $z); },
      'nextDay' => function ($d) { return self::nextDay($d); },
      'dayBefore' => function ($d) { return self::dateOf(self::dayNo($d) - 1); },
      'later' => function ($t, $seconds) { return self::isDate($t) ? self::dateOf(self::dayNo($t) + intdiv($seconds, self::DAY)) : self::iso(self::seconds($t) + $seconds); },
    ];
  }
  /** An imported event's id is made from what the file calls it, so importing it again finds it. */
  private static function keyOf($kind, $s) { return "$kind-" . substr(hash('sha256', $s), 0, 24); }
  /** The rows of a file, or a message saying why there are none. */
  private static function readRows($draft, $how) {
    $look = function ($rows) { return array_map(function ($e) { return EventsImport::look($e); }, $rows); };
    if (preg_match('/^[\s\x{FEFF}]*BEGIN:VCALENDAR/iu', $draft['text'])) {
      $rows = EventsImport::fromIcs($draft['text'], $how, self::helpers());
      return $rows ? ['rows' => $look($rows), 'dates' => null] : ['message' => 'There are no events in that calendar'];
    }
    $table = EventsImport::csvRows($draft['text']);
    $found = EventsImport::columnsOf($table);
    if (!$found) { return ['message' => 'Its first row has to name the columns, with at least Title and Date']; }
    $at = $found['at']['date'] ?? $found['at']['start'];
    $dates = EventsImport::datesIn(array_map(function ($r) use ($at) { return $r['cells'][$at] ?? ''; }, array_slice($table, $found['row'] + 1)));
    $rows = EventsImport::fromCsv($table, $found, ['dates' => $how['dates'] ?: ($dates ?: 'mdy')] + $how, self::helpers());
    return $rows ? ['rows' => $look($rows), 'dates' => $dates] : ['message' => 'There is nothing under its column names'];
  }
  private static function today($ctx, $zone) { return substr(self::said(self::iso(self::now($ctx)), $zone), 0, 10); }
  /** What the file says, what of it is here already, and what a person has to decide. $f: the review form's values. */
  private function review($ctx, $draft, $f) {
    $zone = self::zone(self::text($f['zone'] ?? '')) ? self::text($f['zone']) : self::zoneOf($ctx);
    $dates = in_array($f['dates'] ?? '', ['mdy', 'dmy'], true) ? $f['dates'] : '';
    $keepPast = ($f['past'] ?? '') === 'keep';
    $read = self::readRows($draft, ['zone' => $zone, 'dates' => $dates, 'today' => self::today($ctx, $zone)]);
    if (isset($read['message'])) { return $read; }
    $rows = $read['rows'];
    $events = array_values($ctx->entities->list('event'));
    $byId = array_column($events, null, 'uuid');
    $venues = $this->venuesByName($ctx);
    $questions = [];
    // ---- places: one that is here by that name is that one; one that looks like another is asked about ----
    $places = [];
    foreach ($rows as $i => $e) {
      if ($e['error'] !== '' || $e['venue'] === '') { continue; }
      $key = EventsImport::plain("{$e['venue']} {$e['room']}");
      $at = array_search($key, array_column($places, 'key'), true);
      if ($at === false) { $at = count($places); $places[] = ['key' => $key, 'name' => EventsImport::first($e['venue'], 200), 'room' => EventsImport::first($e['room'], 100), 'address' => EventsImport::first($e['address'], 300), 'use' => null]; }
      $rows[$i]['place'] = $at;
    }
    foreach ($places as $i => $p) {
      $here = null;
      foreach ($venues as $v) { if (EventsImport::plain($v['name'] . ' ' . ($v['room'] ?? '')) === $p['key']) { $here = $v; break; } }
      if (!$here && $p['room'] === '') { foreach ($venues as $v) { if (EventsImport::plain(self::joined([$v['name'], $v['room'] ?? '', $v['address'] ?? ''])) === $p['key']) { $here = $v; break; } } }
      if ($here) { $places[$i]['use'] = $here['uuid']; continue; }
      $near = [];
      foreach ($venues as $v) {
        $like = $p['room'] !== '' ? EventsImport::plain($v['room'] ?? '') === EventsImport::plain($p['room']) && EventsImport::alike($v['name'], $p['name']) : EventsImport::alike(self::venueName($v), $p['name']);
        if ($like) { $near[$v['uuid']] = 'Same as ' . self::venueName($v); }
      }
      foreach (array_slice($places, 0, $i) as $j => $x) {
        if ($x['use'] === null && EventsImport::plain($x['room']) === EventsImport::plain($p['room']) && EventsImport::alike($x['name'], $p['name'])) { $near["place$j"] = 'Same as ' . self::venueName($x) . ', also in this file'; }
      }
      if (!$near) { continue; }
      $options = ['' => 'Choose', 'new' => 'A new venue, ' . self::venueName($p)] + $near;
      $choice = isset($options[self::text($f["venue$i"] ?? '')]) ? self::text($f["venue$i"] ?? '') : '';
      $questions[] = ['property' => "venue$i", 'title' => 'Venue: ' . self::venueName($p), 'options' => $options, 'value' => $choice, 'open' => $choice === ''];
      if ($choice !== '' && $choice !== 'new') { $places[$i]['use'] = strncmp($choice, 'place', 5) === 0 ? (int) substr($choice, 5) : $choice; }
    }
    // ---- groups: only a slip is asked about ----
    $groups = array_values(array_unique(array_column(array_filter($rows, function ($e) { return $e['error'] === '' && $e['group'] !== ''; }), 'group')));
    $named = array_values(array_unique(array_filter(array_map(function ($e) { return $e['group'] ?? ''; }, $events), function ($x) { return $x !== ''; })));
    sort($named, SORT_STRING);
    foreach ($groups as $i => $g) {
      if (in_array($g, $named, true)) { continue; }
      $near = [];
      foreach (array_merge($named, array_slice($groups, 0, $i)) as $x) { if (EventsImport::plain($x) === EventsImport::plain($g) || EventsImport::typo($x, $g)) { $near["is:$x"] = "Same as $x"; } }
      if (!$near) { continue; }
      $options = ['' => 'Choose', 'new' => "A group of its own, $g"] + $near;
      $choice = isset($options[self::text($f["group$i"] ?? '')]) ? self::text($f["group$i"] ?? '') : '';
      $questions[] = ['property' => "group$i", 'title' => "Group: $g", 'options' => $options, 'value' => $choice, 'open' => $choice === ''];
      if (strncmp($choice, 'is:', 3) === 0) { foreach ($rows as $k => $e) { if ($e['group'] === $g) { $rows[$k]['group'] = substr($choice, 3); } } }
    }
    // ---- each event: new, changed, the same, or not to be added ----
    $seen = [];
    foreach ($rows as $i => $e) { $rows[$i] = $this->weighed($ctx, $e, $places, $byId, $seen, $keepPast); }
    $names = [];
    foreach ($venues as $v) { $names[$v['uuid']] = self::venueName($v); }
    return ['rows' => $rows, 'places' => $places, 'questions' => $questions, 'names' => $names, 'dates' => $read['dates'], 'chosen' => ['zone' => $zone, 'dates' => $dates ?: ($read['dates'] ?: 'mdy'), 'past' => $keepPast ? 'keep' : '']];
  }
  /** One row of the file next to what is here: $e with what, and the record it would become. */
  private function weighed($ctx, $e, $places, $byId, &$seen, $keepPast) {
    $e['what'] = 'error';
    if ($e['error'] !== '') { return $e; }
    $out = function ($why) use ($e) { return ['what' => 'out', 'flags' => [$why]] + $e; };
    $mine = preg_match('/^(event-[a-z0-9-]+?)(?:-(\d{8}))?@(.+)$/D', $e['id'], $m) && $m[3] === (string) $ctx->site['id'];
    if ($mine && $m[2] !== '' && isset($byId[$m[1]])) { return $out('One date of an event that is here already'); }
    $before = $mine ? $byId[$m[1]] ?? null : null;
    $mark = '';
    if (!$before) {
      // without an id of its own, an event is known by its title, day and group
      $like = EventsImport::plain($e['title']) . '|' . substr(self::said(self::when($e['start'], $e['zone']) ?: '', $e['zone']), 0, 10) . '|' . EventsImport::plain($e['group']);
      $same = "$like|{$e['start']}|{$e['end']}|" . (isset($e['place']) ? $places[$e['place']]['key'] : '');
      if ($e['id'] === '' && isset($seen[$same])) { return $out('In the file twice'); }
      $seen[$same] = true;
      $n = 1;
      do { $mark = self::keyOf('event', $e['id'] === '' ? $like . '|' . $n++ : "id|{$e['id']}"); } while ($e['id'] === '' && isset($seen[$mark]));
      if (isset($seen[$mark])) { return $out('In the file twice'); }
      $seen[$mark] = true;
      $before = $byId[$mark] ?? null;
    }
    // what the file leaves empty stays as it is here
    $wanted = ['timeZone' => $e['zone']];
    foreach (['title', 'start', 'end', 'status', 'group', 'category', 'description', 'repeats', 'skip', 'cancelledOn'] as $k) { if ($e[$k] !== '') { $wanted[$k] = $e[$k]; } }
    // an event that moved keeps no end from its old day
    if ($before && $e['end'] === '' && self::when($e['start'], $e['zone']) !== $before['start']) { $wanted['end'] = ''; }
    $at = $e['place'] ?? null;
    while ($at !== null && is_int($places[$at]['use'])) { $at = $places[$at]['use']; }
    if ($at !== null) { $wanted['venue'] = $places[$at]['use'] ?? ''; }
    $c = $this->checked($ctx, 'event', $wanted + ($before ?: []) + ['uuid' => $mark, 'title' => '', 'start' => ''], $before);
    if (isset($c['message'])) { $e['error'] = $c['message']; return $e; }
    $e['record'] = $c['record'];
    if ($at !== null && $places[$at]['use'] === null) { $e['newPlace'] = $at; }
    $over = self::endsAt($c['record']) < self::now($ctx) && $c['record']['repeats'] === '';
    if ($before) {
      $changes = [];
      foreach (self::CHANGES as $k => $name) { if (($k === 'venue' && isset($e['newPlace'])) || ($c['record'][$k] ?? '') !== ($before[$k] ?? '')) { $changes[] = $name; } }
      $e['what'] = $changes ? 'update' : 'same';
      if ($changes) { array_unshift($e['flags'], 'Changes its ' . implode(', ', $changes)); }
    } else {
      $e['what'] = $over && !$keepPast ? 'out' : 'new';
      if ($over) { array_unshift($e['flags'], 'Over already'); }
    }
    return $e;
  }
  /** The review, as a screen. */
  private function reviewScreen($ctx, $draft, $q) {
    $r = $this->review($ctx, $draft, $q);
    $name = EventsImport::first(self::text($draft['name'] ?? ''), 100) ?: 'the file';
    $discard = ['id' => 'discard-import', 'label' => 'Discard this import', 'icon' => 'icons:close', 'operation' => 'eventsImportDiscard'];
    $screen = ['title' => 'Review the import', 'description' => "Nothing from $name is on the site yet. Look it over, then add it."];
    if (isset($r['message'])) { return $screen + ['query' => new \stdClass(), 'blocks' => [['type' => 'notice', 'level' => 'error', 'text' => "$name can't be imported. {$r['message']}"], ['type' => 'actions', 'items' => [$discard]]]]; }
    $adds = function ($e) { return $e['what'] === 'new' || $e['what'] === 'update'; };
    $n = array_count_values(array_column($r['rows'], 'what')) + ['new' => 0, 'update' => 0, 'same' => 0, 'out' => 0, 'error' => 0];
    $open = count(array_filter($r['questions'], function ($x) { return $x['open']; }));
    $flagged = count(array_filter($r['rows'], function ($e) use ($adds) { return $adds($e) && array_filter($e['flags'], function ($x) { return strncmp($x, 'Changes its', 11) !== 0; }); }));
    $fields = [['property' => 'zone', 'title' => 'Times are in', 'description' => 'For times the file gives no zone for, such as America/New_York', 'inputMethod' => 'textfield']];
    if ($r['dates'] !== null) { $fields[] = ['property' => 'dates', 'title' => 'Dates like 3/4/2027 are', 'inputMethod' => 'select', 'options' => ['mdy' => 'Month first, March 4', 'dmy' => 'Day first, 3 April']]; }
    $fields[] = ['property' => 'past', 'title' => 'Events that are over', 'inputMethod' => 'select', 'options' => ['' => 'Leave them out', 'keep' => 'Add them too']];
    $values = $r['chosen'];
    foreach (array_slice($r['questions'], 0, self::SHOWN) as $x) {
      $fields[] = ['property' => $x['property'], 'title' => $x['title'], 'description' => 'It looks like one that is here already', 'inputMethod' => 'select', 'options' => $x['options']];
      $values[$x['property']] = $x['value'];
    }
    $pageSize = min(100, max(1, self::whole($q['pageSize'] ?? null, 50)));
    $page = min(max(1, (int) ceil(count($r['rows']) / $pageSize)), max(1, self::whole($q['page'] ?? null, 1)));
    // what needs a look comes first, in the file's own order
    $first = function ($i) use ($r, $adds) { $e = $r['rows'][$i]; return $e['what'] === 'error' ? 0 : ($adds($e) && $e['flags'] ? 1 : 2); };
    $order = array_keys($r['rows']);
    usort($order, function ($a, $b) use ($first) { return $first($a) <=> $first($b) ?: $a <=> $b; });
    $place = function ($e) use ($r) {
      if (!isset($e['place'])) { return ''; }
      return isset($e['newPlace']) ? self::venueName($r['places'][$e['newPlace']]) . ' (new)' : ($r['names'][$e['record']['venue'] ?? ''] ?? self::joined([$e['venue'], $e['room']]));
    };
    $notices = [];
    if ($r['dates'] === '' && empty($q['dates'])) { $notices[] = ['type' => 'notice', 'level' => 'warning', 'text' => 'Nothing in the file says whether 3/4/2027 is March 4 or 3 April. Check that the dates below are right.']; }
    if ($open) { $notices[] = ['type' => 'notice', 'level' => 'warning', 'text' => 'Choose for ' . self::counted($open, 'name') . ' below that may be one you already have.']; }
    return $screen + [
      'query' => $values + ['page' => $page, 'pageSize' => $pageSize],
      'blocks' => array_merge(
        [['type' => 'stats', 'items' => [['label' => 'New', 'value' => $n['new'], 'level' => 'success'], ['label' => 'Updates', 'value' => $n['update'], 'level' => 'info'], ['label' => 'No change', 'value' => $n['same']], ['label' => 'To check', 'value' => $flagged, 'level' => $flagged ? 'warning' : 'info'], ['label' => 'Left out', 'value' => $n['out']], ['label' => "Can't be added", 'value' => $n['error'], 'level' => $n['error'] ? 'error' : 'info']]]],
        $notices,
        [
          ['type' => 'filters', 'fields' => $fields, 'values' => $values],
          [
            'type' => 'table', 'caption' => 'What is in the file', 'rowKey' => 'row', 'select' => true, 'empty' => 'Nothing.',
            'columns' => [['key' => 'what', 'label' => 'What happens'], ['key' => 'title', 'label' => 'Event'], ['key' => 'start', 'label' => 'Starts'], ['key' => 'end', 'label' => 'Ends'], ['key' => 'venue', 'label' => 'Venue'], ['key' => 'group', 'label' => 'Group'], ['key' => 'status', 'label' => 'Status'], ['key' => 'check', 'label' => 'To check']],
            'rows' => array_map(function ($i) use ($r, $place) {
              $e = $r['rows'][$i];
              $c = $e['record'] ?? null;
              $check = array_filter(array_merge([$e['error']], $e['flags'], [$c ? self::repeatWords($c) : '']), function ($x) { return $x !== ''; });
              return ['row' => $i, 'what' => self::LABELS[$e['what']], 'title' => $e['title'], 'start' => $c ? self::said($c['start'], $c['timeZone']) : $e['start'], 'end' => $c ? self::said($c['end'], $c['timeZone']) : $e['end'], 'venue' => $place($e), 'group' => $e['group'], 'status' => $c ? $c['status'] : $e['status'], 'check' => implode('. ', $check)];
            }, array_slice($order, ($page - 1) * $pageSize, $pageSize)),
            'paging' => ['page' => $page, 'pageSize' => $pageSize, 'total' => count($r['rows']), 'pageSizes' => [25, 50, 100]],
          ],
          ['type' => 'actions', 'items' => [
            ['id' => 'accept-import', 'label' => 'Add ' . self::counted($n['new'] + $n['update'], 'event') . ' to the site', 'icon' => 'icons:check', 'variant' => 'primary', 'operation' => 'eventsImportAccept', 'filters' => true],
            ['id' => 'accept-checked', 'label' => 'Add only what is checked', 'icon' => 'icons:done-all', 'operation' => 'eventsImportAccept', 'filters' => true, 'selection' => 'required'],
            $discard,
          ]],
        ]
      ),
    ];
  }
  /** Put what was reviewed on the site: new venues first, then events. $ids: only these rows. */
  private function acceptImport($ctx, $draft, $f, $ids) {
    $r = $this->review($ctx, $draft, $f);
    if (isset($r['message'])) { return self::bad(422, $r['message']); }
    $open = array_filter($r['questions'], function ($x) { return $x['open']; });
    if ($open) { return self::bad(422, 'Choose first: ' . implode('; ', array_slice(array_column($open, 'title'), 0, 5))); }
    $only = $ids === null ? null : array_map('intval', array_filter($ids, 'is_numeric'));
    $wanted = array_filter($r['rows'], function ($e, $i) use ($only) { return in_array($e['what'], ['new', 'update'], true) && ($only === null || in_array($i, $only, true)); }, ARRAY_FILTER_USE_BOTH);
    if (!$wanted) { return self::bad(422, 'None of that is new or changed'); }
    $site = (string) $ctx->site['id'];
    $done = ['new' => 0, 'update' => 0, 'venues' => 0];
    $failed = [];
    self::$importing[$site] = true;
    try {
      // the new venues first, so an event names one that is there
      $places = array_values(array_unique(array_filter(array_column($wanted, 'newPlace'), function ($at) { return $at !== null; })));
      $venues = array_map(function ($at) use ($ctx, $r) {
        $place = $r['places'][$at];
        $id = self::keyOf('venue', $place['key']);
        // one that had this name and was given another since stays as it is
        return ['uuid' => $ctx->entities->get('venue', $id) ? self::newId($ctx, 'venue') : $id, 'name' => $place['name'], 'room' => $place['room'], 'address' => $place['address']];
      }, $places);
      $made = [];
      $refused = [];
      foreach (self::saveAll($ctx, 'venue', $venues) as $i => $v) {
        if (isset($v['body'])) { $refused[$places[$i]] = $v['body']['error']; } else { $made[$places[$i]] = $v['uuid']; $done['venues']++; }
      }
      $ready = array_filter($wanted, function ($e) use ($refused) { return !isset($e['newPlace'], $refused[$e['newPlace']]); });
      $saved = self::saveAll($ctx, 'event', array_values(array_map(function ($e) use ($made) { return isset($e['newPlace']) ? array_merge($e['record'], ['venue' => $made[$e['newPlace']]]) : $e['record']; }, $ready)));
      $saved = $ready ? array_combine(array_keys($ready), $saved) : [];
      foreach ($wanted as $k => $e) {
        $error = isset($saved[$k]) ? ($saved[$k]['body']['error'] ?? null) : $refused[$e['newPlace']];
        if ($error !== null) { $failed[] = "{$e['title']}: $error"; } else { $done[$e['what']]++; }
      }
    } finally {
      unset(self::$importing[$site]);
    }
    $this->writeFiles($ctx);
    $ctx->storage->write('import', new \stdClass());
    $said = self::joined([$done['new'] ? 'Added ' . self::counted($done['new'], 'event') : '', $done['update'] ? "updated {$done['update']}" : '', $done['venues'] ? 'added ' . self::counted($done['venues'], 'venue') : '']);
    return ['message' => ($said !== '' ? ucfirst($said) : 'Nothing was added') . ($failed ? '. ' . count($failed) . ' could not be: ' . implode('; ', array_slice($failed, 0, 3)) : '')];
  }
  private static function draftOf($ctx) {
    $d = json_decode(json_encode($ctx->storage->read('import')), true);
    return is_array($d) && is_string($d['text'] ?? null) ? $d : null;
  }
  private function venuesByName($ctx) {
    $list = array_values($ctx->entities->list('venue'));
    usort($list, function ($a, $b) { return strcmp(mb_strtolower($a['name'], 'UTF-8'), mb_strtolower($b['name'], 'UTF-8')) ?: strcmp($a['room'] ?? '', $b['room'] ?? '') ?: strcmp($a['uuid'], $b['uuid']); });
    return $list;
  }
  private static function whole($v, $default) { return is_numeric($v) && (int) $v !== 0 ? (int) $v : $default; }

  // ---- the views plugin ----
  const VIEW_FIELDS = [
    ['name' => 'title', 'title' => 'Title', 'type' => 'text'], ['name' => 'start', 'title' => 'Starts', 'type' => 'date'], ['name' => 'end', 'title' => 'Ends', 'type' => 'date'],
    ['name' => 'venue', 'title' => 'Venue', 'type' => 'text'], ['name' => 'status', 'title' => 'Status', 'type' => 'text'], ['name' => 'group', 'title' => 'Group', 'type' => 'text'], ['name' => 'category', 'title' => 'Category', 'type' => 'text'],
    ['name' => 'description', 'title' => 'Description', 'type' => 'text'], ['name' => 'timeZone', 'title' => 'Time zone', 'type' => 'text'], ['name' => 'url', 'title' => 'Link', 'type' => 'link'], ['name' => 'page', 'title' => 'Page about it', 'type' => 'page', 'show' => false],
  ];
  /**
   * Implements contract views.source, operation describe.
   *
   * Offers the site's events to views, in place of what the entity's own fields would say.
   *
   * @param object $ctx
   * @return array  { title, sources }
   */
  public function viewsSourceDescribe($ctx) { return ['title' => 'Events', 'sources' => [['id' => 'event', 'title' => 'Events', 'fields' => self::VIEW_FIELDS]]]; }
  /**
   * Implements contract views.source, operation records.
   *
   * Every event with its venue's name, each time of a repeating one on its own, in time order.
   *
   * @param object $ctx
   * @return array  { records }
   */
  public function viewsSourceRecords($ctx) {
    $since = self::now($ctx) - self::KEEP_PAST_DAYS * self::DAY;
    $links = $this->pageLinks($ctx);
    $all = [];
    foreach ($this->views($ctx) as $e) { array_push($all, ...($e['repeats'] !== '' ? self::between([$e], $since, 0, self::now($ctx)) : [$e])); }
    usort($all, [self::class, 'byTime']);
    return ['records' => array_map(function ($e) use ($ctx, $links) {
      $link = $links[$e['page']] ?? null;
      return [
        'id' => $e['occurrence'] !== '' ? "{$e['uuid']}-{$e['occurrence']}" : $e['uuid'], 'title' => $e['title'], 'start' => $e['start'], 'end' => $e['end'], 'venue' => $e['venue'] ? self::venueName($e['venue']) : '', 'status' => $e['status'],
        'group' => $e['group'], 'category' => $e['category'], 'description' => $e['description'], 'timeZone' => $e['timeZone'], 'url' => $link !== null ? substr($link, strlen($ctx->site['url'])) : '', 'page' => $link !== null ? $e['page'] : '',
      ];
    }, $all)];
  }
  /**
   * Implements contract views.display, operation describe.
   *
   * Offers the month and the agenda of the event-schedule block to any view with a date.
   *
   * @param object $ctx
   * @return array  { title, displays }
   */
  public function viewsDisplayDescribe($ctx) {
    return ['title' => 'Events', 'displays' => array_map(function ($d) { return ['id' => $d[0], 'title' => $d[1], 'element' => 'event-schedule', 'attributes' => ['layout' => $d[0]], 'needs' => ['date'], 'whole' => true]; }, [['month', 'Month calendar'], ['agenda', 'Agenda by day']])];
  }

  /**
   * Implements hook config.before.save.
   *
   * Refuses a time zone that is not a known one.
   *
   * @param object $ctx  subject: the settings being saved (values).
   * @return array  the settings, or a veto.
   */
  public function configBeforeSave($ctx) {
    $z = self::text($ctx->subject['values']['timeZone'] ?? '');
    return $z !== '' && !self::zone($z) ? $ctx->veto("\"$z\" is not a time zone; use one like America/New_York", 422) : $ctx->subject;
  }

  /**
   * Implements hook config.after.save.
   *
   * Writes the files again, which name the site's time zone.
   *
   * @param object $ctx
   * @return void
   */
  public function configAfterSave($ctx) { if ($ctx->site) { $this->writeFiles($ctx); } }

  /**
   * Implements hook entity.before.create.
   *
   * Holds a new event or venue to the rules, whoever writes it: a title and a real time, an end that is not before the
   * start, a known zone, status, venue and page; a venue's name only once.
   *
   * @param object $ctx  subject: the record; entityType: event or venue.
   * @return array  the record as it is kept, or a veto.
   */
  public function entityBeforeCreate($ctx) { return $this->guard($ctx); }

  /**
   * Implements hook entity.before.update.
   *
   * The same rules for a change; an event's sequence goes up, so subscribed calendars take the newer version.
   *
   * @param object $ctx  subject: the record as changed; previous: as stored.
   * @return array  the record as it is kept, or a veto.
   */
  public function entityBeforeUpdate($ctx) { return $this->guard($ctx); }

  /**
   * Implements hook entity.before.delete.
   *
   * Keeps a venue that events still name.
   *
   * @param object $ctx  subject: the venue.
   * @return array  the venue, or a veto.
   */
  public function entityBeforeDelete($ctx) {
    $n = count(array_filter($ctx->entities->list('event'), function ($e) use ($ctx) { return ($e['venue'] ?? '') === $ctx->subject['uuid']; }));
    return $n ? $ctx->veto("$n " . ($n === 1 ? 'event uses' : 'events use') . ' this venue', 409) : $ctx->subject;
  }

  /**
   * Implements hook entity.after.create.
   *
   * Writes the files again after an event or a venue was added.
   *
   * @param object $ctx
   * @return void
   */
  public function entityAfterCreate($ctx) { $this->writeFiles($ctx); }

  /**
   * Implements hook entity.after.update.
   *
   * Writes the files again after an event or a venue changed.
   *
   * @param object $ctx
   * @return void
   */
  public function entityAfterUpdate($ctx) { $this->writeFiles($ctx); }

  /**
   * Implements hook entity.after.delete.
   *
   * Writes the files again after an event or a venue was deleted.
   *
   * @param object $ctx
   * @return void
   */
  public function entityAfterDelete($ctx) { $this->writeFiles($ctx); }

  /**
   * Implements hook rebuild.after.
   *
   * Writes events.json and the calendars with everything else the site generates, static publishes included.
   *
   * @param object $ctx
   * @return void
   */
  public function rebuildAfter($ctx) { if ($ctx->site) { $this->writeFiles($ctx); } }

  /**
   * Implements hook describe.before.
   *
   * Adds a schema.org Event for each coming event the page is about or shows in an event-schedule block, the next time
   * of one that repeats. Tentative events are left out: they are not announced as happening.
   *
   * @param object $ctx  subject: { page: { id, slug } or null, graph }.
   * @return array|null  the subject with the events added.
   */
  public function describeBefore($ctx) {
    $s = $ctx->subject;
    if (empty($s['page'])) { return null; }
    $page = $ctx->entities->get('page', $s['page']['id']);
    $blocks = [];
    preg_match_all('/<event-schedule\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i', (string) ($page['content'] ?? ''), $found);
    foreach ($found[1] as $attributes) {
      $attr = function ($name) use ($attributes) {
        if (!preg_match('/\s' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $attributes, $a)) { return ''; }
        return trim(str_replace(['&quot;', '&#39;', '&#039;', '&lt;', '&gt;', '&amp;'], ['"', "'", "'", '<', '>', '&'], $a[2] ?? $a[1]));
      };
      $blocks[] = ['group' => $attr('group'), 'category' => $attr('category'), 'event' => $attr('event')];
    }
    $now = self::now($ctx);
    $shown = function ($e) use ($s, $blocks) {
      if ($e['page'] === $s['page']['id']) { return true; }
      foreach ($blocks as $b) {
        if ($b['event'] !== '' ? $b['event'] === $e['uuid'] : ($b['group'] === '' || $b['group'] === $e['group']) && ($b['category'] === '' || $b['category'] === $e['category'])) { return true; }
      }
      return false;
    };
    // of one that repeats, the next time
    $events = [];
    foreach (self::between(array_filter($this->views($ctx), function ($e) use ($shown) { return $e['status'] !== 'tentative' && $shown($e); }), $now) as $e) { $events += [$e['uuid'] => $e]; }
    $events = array_slice(array_values($events), 0, self::MAX_NODES);
    if (!$events) { return null; }
    $links = $this->pageLinks($ctx);
    $status = ['scheduled' => 'EventScheduled', 'cancelled' => 'EventCancelled', 'postponed' => 'EventPostponed'];
    foreach ($events as $e) {
      $node = ['@type' => 'Event'] + (($ctx->site['hasUrl'] ?? true) ? ['@id' => "{$ctx->site['url']}#event-{$e['uuid']}"] : []) + ['name' => $e['title'], 'startDate' => $e['start'], 'eventStatus' => "https://schema.org/{$status[$e['status']]}"];
      if ($e['end'] !== '') { $node['endDate'] = $e['end']; }
      if ($e['description'] !== '') { $node['description'] = $e['description']; }
      if ($e['venue']) { $node['location'] = ['@type' => 'Place', 'name' => self::venueName($e['venue']), 'address' => $e['venue']['address'] !== '' ? $e['venue']['address'] : $e['venue']['name']]; }
      if (($ctx->site['hasUrl'] ?? true) && isset($links[$e['page']])) { $node['url'] = $links[$e['page']]; }
      $s['graph'][] = $node;
    }
    return $s;
  }

  /**
   * Implements operation eventsList.
   *
   * Events in time order with their venues: from now on, or between from and to; one group or category when asked. Each
   * time of a repeating event is one of its own, named by its date in occurrence.
   *
   * @param object $ctx
   * @param array $req  query { from, to, group, category, limit }.
   * @return array  { timeZone, total, events }.
   */
  public function eventsList($ctx, $req) {
    $q = $req['query'] ?? [];
    $zone = self::zoneOf($ctx);
    $from = self::when($q['from'] ?? '', $zone);
    $to = self::when($q['to'] ?? '', $zone);
    if ($from === false || $to === false) { return self::bad(422, 'Write from and to like 2027-01-15 or 2027-01-15 18:00'); }
    $at = function ($t) use ($zone) { return self::seconds(self::isDate($t) ? self::when("$t 00:00", $zone) : $t); };
    $after = $from ? $at($from) : self::now($ctx);
    $group = self::text($q['group'] ?? '');
    $category = self::text($q['category'] ?? '');
    $found = self::between(array_filter($this->views($ctx), function ($e) use ($group, $category) {
      return ($group === '' || $e['group'] === $group) && ($category === '' || $e['category'] === $category);
    }), $after, $to ? $at($to) : 0);
    $limit = min(500, max(1, self::whole($q['limit'] ?? null, 50)));
    return ['timeZone' => $zone, 'total' => count($found), 'events' => array_slice($found, 0, $limit)];
  }

  /**
   * Implements operation eventsGet.
   *
   * One event with its venue.
   *
   * @param object $ctx
   * @param array $req  params.id.
   * @return array  the event, or a 404 response.
   */
  public function eventsGet($ctx, $req) {
    foreach ($this->views($ctx) as $e) { if ($e['uuid'] === $req['params']['id']) { return ['status' => 200, 'body' => $e]; } }
    return self::bad(404, 'No such event');
  }

  /**
   * Implements operation eventsCreate.
   *
   * Adds an event.
   *
   * @param object $ctx
   * @param array $req  body: the event's fields.
   * @return array  the stored event, or a 422 response.
   */
  public function eventsCreate($ctx, $req) { return self::answer($this->create($ctx, 'event', $req['body'] ?? [])); }

  /**
   * Implements operation eventsAgentAdd.
   *
   * Adds an event for an agent over MCP, scheduled, or tentative when it says so.
   *
   * @param object $ctx
   * @param array $req  body: title, start and the other fields an agent may give, tentative.
   * @return array  the event as stored, or a 422 response.
   */
  public function eventsAgentAdd($ctx, $req) {
    $a = self::forAgent($req['body'] ?? [], self::AGENT_ADDS);
    return $a['refused'] ?? self::answer($this->create($ctx, 'event', $a['body'] + ['status' => $a['tentative'] ? 'tentative' : 'scheduled']));
  }
  /**
   * Implements operation eventsAgentChange.
   *
   * Changes what an event says for an agent over MCP; it can't cancel it, take a date away or change how it repeats.
   *
   * @param object $ctx
   * @param array $req  params.id; body: the fields to change.
   * @return array  the event as stored, or a 404/422 response.
   */
  public function eventsAgentChange($ctx, $req) {
    $a = self::forAgent($req['body'] ?? [], self::AGENT_CHANGES);
    return $a['refused'] ?? self::answer($this->update($ctx, 'event', $req['params']['id'], $a['body']));
  }
  /**
   * Implements operation eventsUpdate.
   *
   * Changes an event; fields left out stay as they are.
   *
   * @param object $ctx
   * @param array $req  params.id, body.
   * @return array  the stored event, or a 404/422 response.
   */
  public function eventsUpdate($ctx, $req) { return self::answer($this->update($ctx, 'event', $req['params']['id'], $req['body'] ?? [])); }

  /**
   * Implements operation eventsCancel.
   *
   * Marks an event cancelled, or one date of a repeating event. It stays in the calendars, so people who subscribed see
   * that it is off.
   *
   * @param object $ctx
   * @param array $req  params.id; body.date for one date.
   * @return array  the stored event, or a 404/422 response.
   */
  public function eventsCancel($ctx, $req) { return self::answer($this->cancel($ctx, $req['params']['id'], self::text($req['body']['date'] ?? ''))); }

  /**
   * Implements operation eventsDelete.
   *
   * Deletes an event.
   *
   * @param object $ctx
   * @param array $req  params.id.
   * @return array  { deleted: true }, or a 404 response.
   */
  public function eventsDelete($ctx, $req) { return $this->remove($ctx, 'event', $req['params']['id']); }

  /**
   * Implements operation eventsVenues.
   *
   * The site's venues by name.
   *
   * @param object $ctx
   * @param array $req
   * @return array  { venues }.
   */
  public function eventsVenues($ctx, $req) { return ['venues' => $this->venuesByName($ctx)]; }

  /**
   * Implements operation eventsVenueCreate.
   *
   * Adds a venue.
   *
   * @param object $ctx
   * @param array $req  body { name, room, address, mapUrl }.
   * @return array  the stored venue, or a 409/422 response.
   */
  public function eventsVenueCreate($ctx, $req) { return self::answer($this->create($ctx, 'venue', $req['body'] ?? [])); }

  /**
   * Implements operation eventsVenueUpdate.
   *
   * Changes a venue, and with it every event held there.
   *
   * @param object $ctx
   * @param array $req  params.id, body.
   * @return array  the stored venue, or a 404/409/422 response.
   */
  public function eventsVenueUpdate($ctx, $req) { return self::answer($this->update($ctx, 'venue', $req['params']['id'], $req['body'] ?? [])); }

  /**
   * Implements operation eventsVenueDelete.
   *
   * Deletes a venue no event uses.
   *
   * @param object $ctx
   * @param array $req  params.id.
   * @return array  { deleted: true }, or a 404/409 response.
   */
  public function eventsVenueDelete($ctx, $req) { return $this->remove($ctx, 'venue', $req['params']['id']); }

  /**
   * Implements operation eventsScreen.
   *
   * The screen Configure opens: a form for one event or venue, and the events and venues the site has.
   *
   * @param object $ctx
   * @param array $req  query { edit, page, pageSize }: edit is "venue", "event:<uuid>" or "venue:<uuid>".
   * @return array  a screen document (schema/admin-screen.schema.json).
   */
  public function eventsScreen($ctx, $req) {
    $q = $req['query'] ?? [];
    $draft = self::draftOf($ctx);
    if ($draft) { return $this->reviewScreen($ctx, $draft, $q); }
    $zone = self::zoneOf($ctx);
    $venues = $this->venuesByName($ctx);
    $events = $this->views($ctx);
    $now = self::now($ctx);
    $next = [];
    foreach ($events as $e) { $coming = self::between([$e], $now); if ($coming) { $next[$e['uuid']] = $coming[0]; } }
    $over = function ($e) use ($next) { return !isset($next[$e['uuid']]); };
    $shownAt = function ($e) use ($next) { return $next[$e['uuid']] ?? $e; };
    // what is coming first, then what is over, latest first
    $soon = array_values(array_filter($events, function ($e) use ($over) { return !$over($e); }));
    usort($soon, function ($a, $b) use ($next) { return self::byTime($next[$a['uuid']], $next[$b['uuid']]); });
    $listed = array_merge($soon, array_reverse(array_values(array_filter($events, $over))));
    $row = self::rowOf($q['edit'] ?? '');
    $record = null;
    foreach ($row ? ($row['kind'] === 'event' ? $events : $venues) : [] as $x) { if ($x['uuid'] === $row['id']) { $record = $x; } }
    $kind = $record ? $row['kind'] : (self::text($q['edit'] ?? '') === 'venue' ? 'venue' : 'event');
    $edit = $record ? "$kind:{$record['uuid']}" : ($kind === 'venue' ? 'venue' : '');
    $options = ['' => 'A new event', 'venue' => 'A new venue'];
    foreach ($listed as $e) { $options["event:{$e['uuid']}"] = "{$e['title']}, " . self::said($shownAt($e)['start'], $e['timeZone']); }
    foreach ($venues as $v) { $options["venue:{$v['uuid']}"] = 'Venue: ' . self::venueName($v); }
    $choose = ['property' => 'edit', 'title' => 'Working on', 'description' => 'Choose, then apply, to open another one', 'inputMethod' => 'select', 'options' => $options];
    $field = function ($property, $title, $description = '', $options = null) {
      return ['property' => $property, 'title' => $title] + ($description !== '' ? ['description' => $description] : []) + ['inputMethod' => $options ? 'select' : 'textfield'] + ($options ? ['options' => $options] : []);
    };
    if ($kind === 'venue') {
      $v = $record ?: [];
      $fields = [$choose, $field('name', 'Name'), $field('room', 'Room, field or sheet'), $field('address', 'Address'), $field('mapUrl', 'Map link')];
      $values = ['edit' => $edit, 'name' => $v['name'] ?? '', 'room' => $v['room'] ?? '', 'address' => $v['address'] ?? '', 'mapUrl' => $v['mapUrl'] ?? ''];
    } else {
      $e = $record ?: ['status' => 'scheduled', 'timeZone' => $zone];
      $how = self::ruleForm($e['repeats'] ?? '');
      $places = ['' => 'None'];
      foreach ($venues as $v) { $places[$v['uuid']] = self::venueName($v); }
      $pages = ['' => 'None'];
      foreach ($ctx->entities->list('page') as $p) { $pages[$p['id']] = ($p['title'] ?? '') !== '' ? $p['title'] : $p['id']; }
      $fields = [
        $choose, $field('title', 'Title'),
        $field('start', 'Start', 'Such as 2027-01-15 18:00, or 2027-01-15 for all day'),
        $field('end', 'End', 'The same way; empty when not known'),
        $field('timeZone', 'Time zone', 'Such as America/New_York'),
        $field('freq', 'Repeats', 'The start and end above are the first time', ['' => 'Does not repeat', 'DAILY' => 'Every day', 'WEEKLY' => 'Every week', 'MONTHLY' => 'Every month on the same date', 'MONTHLYDAY' => 'Every month on the same weekday, such as the second Tuesday', 'MONTHLYLAST' => 'Every month on the last such weekday', 'YEARLY' => 'Every year']),
        array_merge($field('every', 'Repeat every', '2 is every other day, week, month or year'), ['inputMethod' => 'number']),
        $field('days', 'Days of the week', "For every week, such as Mon, Wed; empty for the start's own day"),
        $field('until', 'Last date', 'Such as 2027-05-01; empty when it goes on'),
        $field('skip', 'Not on', 'Dates it does not happen, such as 2027-02-12, 2027-02-19; for one that moved, add an event of its own'),
        $field('cancelledOn', 'Cancelled on', 'Dates people should see as cancelled'),
        $field('venue', 'Venue', '', $places),
        $field('status', 'Status', '', ['scheduled' => 'Scheduled', 'tentative' => 'Tentative', 'cancelled' => 'Cancelled', 'postponed' => 'Postponed']),
        $field('group', 'Group', 'A team, section or track; each gets its own calendar'),
        $field('category', 'Category', 'Such as Practice or Workshop'),
        $field('page', 'Page about it', '', $pages),
        $field('description', 'Description'),
      ];
      $values = ['edit' => $edit, 'title' => $e['title'] ?? '', 'start' => self::said($e['start'] ?? '', $e['timeZone']), 'end' => self::said($e['end'] ?? '', $e['timeZone']), 'timeZone' => $e['timeZone']] + $how + ['skip' => $e['skip'] ?? '', 'cancelledOn' => $e['cancelledOn'] ?? '', 'venue' => $e['venue']['uuid'] ?? '', 'status' => $e['status'], 'group' => $e['group'] ?? '', 'category' => $e['category'] ?? '', 'page' => $e['page'] ?? '', 'description' => $e['description'] ?? ''];
    }
    $pageSize = min(100, max(1, self::whole($q['pageSize'] ?? null, 25)));
    $page = min(max(1, (int) ceil(count($listed) / $pageSize)), max(1, self::whole($q['page'] ?? null, 1)));
    $uses = function ($v) use ($events) { return count(array_filter($events, function ($e) use ($v) { return $e['venue'] && $e['venue']['uuid'] === $v['uuid']; })); };
    $rowAction = ['label' => 'Edit', 'icon' => 'icons:create', 'param' => 'edit'];
    return [
      'title' => 'Events',
      'description' => "New events are in $zone unless you say otherwise. People can subscribe to events.ics in their own calendar. An event that repeats is listed once, with its next time.",
      'query' => ['edit' => $edit, 'page' => $page, 'pageSize' => $pageSize],
      'blocks' => [
        ['type' => 'filters', 'fields' => $fields, 'values' => $values],
        ['type' => 'actions', 'items' => [['id' => 'save', 'label' => $record ? "Save $kind" : "Add $kind", 'icon' => 'icons:save', 'variant' => 'primary', 'operation' => 'eventsScreenSave', 'filters' => true, 'body' => ['edit' => $edit]], ['id' => 'import', 'label' => 'Import a schedule', 'icon' => 'icons:file-upload', 'operation' => 'eventsImport', 'file' => ['accept' => ['.csv', '.ics'], 'maxBytes' => EventsImport::MAX_BYTES, 'tooBig' => 'That file is over 1 MB. Split it, or save only the schedule.']]]],
        [
          'type' => 'table', 'caption' => 'Events', 'rowKey' => 'id', 'select' => true, 'rowAction' => $rowAction, 'empty' => 'No events yet.',
          'columns' => [['key' => 'title', 'label' => 'Event'], ['key' => 'start', 'label' => 'Starts'], ['key' => 'end', 'label' => 'Ends'], ['key' => 'repeats', 'label' => 'Repeats'], ['key' => 'zone', 'label' => 'Time zone'], ['key' => 'venue', 'label' => 'Venue'], ['key' => 'group', 'label' => 'Group'], ['key' => 'status', 'label' => 'Status']],
          'rows' => array_map(function ($e) use ($over, $shownAt) {
            return ['id' => "event:{$e['uuid']}", 'title' => $e['title'], 'start' => self::said($shownAt($e)['start'], $e['timeZone']), 'end' => self::said($shownAt($e)['end'], $e['timeZone']), 'repeats' => self::repeatWords($e), 'zone' => $e['timeZone'], 'venue' => $e['venue'] ? self::venueName($e['venue']) : '', 'group' => $e['group'], 'status' => $over($e) ? "{$e['status']}, over" : $shownAt($e)['status']];
          }, array_slice($listed, ($page - 1) * $pageSize, $pageSize)),
          'paging' => ['page' => $page, 'pageSize' => $pageSize, 'total' => count($listed), 'pageSizes' => [25, 50, 100]],
        ],
        [
          'type' => 'table', 'caption' => 'Venues', 'rowKey' => 'id', 'select' => true, 'rowAction' => $rowAction, 'empty' => 'No venues yet.',
          'columns' => [['key' => 'name', 'label' => 'Venue'], ['key' => 'room', 'label' => 'Room'], ['key' => 'address', 'label' => 'Address'], ['key' => 'events', 'label' => 'Events', 'kind' => 'number']],
          'rows' => array_map(function ($v) use ($uses) { return ['id' => "venue:{$v['uuid']}", 'name' => $v['name'], 'room' => $v['room'] ?? '', 'address' => $v['address'] ?? '', 'events' => $uses($v)]; }, $venues),
        ],
        ['type' => 'actions', 'items' => [
          ['id' => 'cancel', 'label' => 'Cancel events', 'icon' => 'notification:event-busy', 'operation' => 'eventsScreenCancel', 'selection' => 'required', 'confirm' => 'Cancel what is checked? An event that repeats is cancelled on every date; for one date, edit it and use Cancelled on.'],
          ['id' => 'delete', 'label' => 'Delete', 'icon' => 'icons:delete', 'variant' => 'danger', 'operation' => 'eventsScreenDelete', 'selection' => 'required', 'confirm' => 'Delete what is checked? An event people may have in their calendars is better cancelled, so they see it is off.'],
        ]],
      ],
    ];
  }

  /**
   * Implements operation eventsScreenSave.
   *
   * Saves the screen's form: a new event or venue, or changes to the one that is open.
   *
   * @param object $ctx
   * @param array $req  body { edit: what the form was drawn for, filters: its values }.
   * @return array  { message }, or a 404/409/422 response.
   */
  public function eventsScreenSave($ctx, $req) {
    $b = $req['body'] ?? [];
    $f = is_array($b['filters'] ?? null) ? $b['filters'] : [];
    // choosing another one does not load it until it is applied: these values are not that one's
    if (self::text($f['edit'] ?? '') !== self::text($b['edit'] ?? '')) { return self::bad(409, 'Apply your choice under Working on first, then save'); }
    $row = self::rowOf($b['edit'] ?? '');
    $kind = $row ? $row['kind'] : (self::text($b['edit'] ?? '') === 'venue' ? 'venue' : 'event');
    if ($kind === 'event' && isset($f['freq'])) {
      $named = self::text($f['timeZone'] ?? '');
      $how = self::formRule($f, self::zone($named) ? $named : self::zoneOf($ctx));
      if (isset($how['message'])) { return self::bad(422, $how['message']); }
      $f['repeats'] = $how['rule'];
    }
    $r = $row ? $this->update($ctx, $kind, $row['id'], $f) : $this->create($ctx, $kind, $f);
    if (isset($r['body'])) { return $r; }
    $stray = $kind === 'event' ? self::strayDates($r) : [];
    return ['message' => ($kind === 'event' ? 'Event' : 'Venue') . ($row ? ' saved' : ' added') . ($stray ? '. It does not happen on ' . implode(', ', array_slice($stray, 0, 5)) . ' anyway: check that date' : '')];
  }

  /**
   * Implements operation eventsImport.
   *
   * Takes a .csv or .ics file to be looked over. It waits in a private store: no event is made or changed.
   *
   * @param object $ctx
   * @param array $req  body.file { name, text }.
   * @return array  { message }, or a 422 response saying what is wrong with the file.
   */
  public function eventsImport($ctx, $req) {
    $file = json_decode(json_encode($req['body']['file'] ?? []), true) ?: [];
    $written = is_string($file['text'] ?? null) ? $file['text'] : '';
    if (EventsImport::clean($written) === '') { return self::bad(422, 'Choose a .csv or .ics file with a schedule in it'); }
    if (strncmp($written, "PK\x03\x04", 4) === 0) { return self::bad(422, 'That is an Excel file. In Excel, save it as CSV and choose that one'); }
    if (strlen($written) > EventsImport::MAX_BYTES * 1.5) { return self::bad(422, 'That file is too big; save only the schedule'); }
    $draft = ['name' => EventsImport::first(self::text($file['name'] ?? ''), 100), 'at' => self::iso(self::now($ctx)), 'text' => $written];
    $zone = self::zoneOf($ctx);
    $read = self::readRows($draft, ['zone' => $zone, 'dates' => '', 'today' => self::today($ctx, $zone)]);
    if (isset($read['message'])) { return self::bad(422, $read['message']); }
    $n = count($read['rows']);
    if ($n > EventsImport::MAX_ROWS) { return self::bad(422, "It has $n events; import up to " . EventsImport::MAX_ROWS . ' at a time'); }
    $ctx->storage->write('import', $draft);
    return ['message' => 'Read ' . self::counted($n, 'event') . '. Look them over, then add them'];
  }
  /**
   * Implements operation eventsImportAccept.
   *
   * Adds what the review shows to the site: new venues, new events and changes to ones imported before.
   *
   * @param object $ctx
   * @param array $req  body { filters: the review form's values, ids: only these rows }.
   * @return array  { message }, or a 404/422 response.
   */
  public function eventsImportAccept($ctx, $req) {
    $draft = self::draftOf($ctx);
    $b = json_decode(json_encode($req['body'] ?? []), true) ?: [];
    if (!$draft) { return self::bad(404, 'There is no import to add'); }
    // one change, however many events: what follows a saved event (a view's files, a commit) follows once
    return $ctx->runTransaction(function () use ($ctx, $draft, $b) { return $this->acceptImport($ctx, $draft, is_array($b['filters'] ?? null) ? $b['filters'] : [], is_array($b['ids'] ?? null) ? $b['ids'] : null); }, ['bulk' => true, 'origin' => 'eventsImport']);
  }
  /**
   * Implements operation eventsImportDiscard.
   *
   * Forgets the file that is waiting to be looked over.
   *
   * @param object $ctx
   * @return array  { message }.
   */
  public function eventsImportDiscard($ctx) {
    $ctx->storage->write('import', new \stdClass());
    return ['message' => 'The import was discarded'];
  }
  /**
   * Implements operation eventsScreenCancel.
   *
   * Marks the events checked on the screen as cancelled.
   *
   * @param object $ctx
   * @param array $req  body.ids: row ids.
   * @return array  { message }.
   */
  public function eventsScreenCancel($ctx, $req) {
    $n = 0;
    foreach (self::idsOf($req) as $row) {
      if ($row['kind'] === 'event' && !isset($this->update($ctx, 'event', $row['id'], ['status' => 'cancelled'])['body'])) { $n++; }
    }
    return ['message' => "Cancelled $n " . ($n === 1 ? 'event' : 'events')];
  }

  /**
   * Implements operation eventsScreenDelete.
   *
   * Deletes the events and venues checked on the screen; a venue that events still use stays.
   *
   * @param object $ctx
   * @param array $req  body.ids: row ids.
   * @return array  { message }.
   */
  public function eventsScreenDelete($ctx, $req) {
    $n = 0;
    $kept = 0;
    $rows = self::idsOf($req);
    // events first, so a venue checked with its last event can go
    usort($rows, function ($a, $b) { return strcmp($a['kind'], $b['kind']); });
    foreach ($rows as $row) {
      $r = $this->remove($ctx, $row['kind'], $row['id']);
      if (!empty($r['deleted'])) { $n++; } elseif (($r['status'] ?? null) === 409) { $kept++; }
    }
    return ['message' => "Deleted $n" . ($kept ? ". Kept $kept " . ($kept === 1 ? 'venue' : 'venues') . ' that events use' : '')];
  }
}
