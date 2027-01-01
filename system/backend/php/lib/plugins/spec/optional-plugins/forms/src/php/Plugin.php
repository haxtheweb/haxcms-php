<?php
// Forms (PHP). Mirrors src/nodejs/index.js; both must answer the same.
// Security (anonymous): no address or browser is read from a request anywhere in this file. What is kept is what the person
// typed, when, and on which page. Who is visiting ($ctx->visitor) opens a private site's forms, and is kept only by a form
// that is from the person signed in, which says so on the page.
class FormsPlugin {
  const HOUR = 3600000;
  const DAY = 86400000;
  const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
  const NAME = '/^f[1-9]\d{0,3}$/D';
  const NUMBER = '/^-?\d{1,12}(\.\d{1,6})?$/D';
  const EMAIL = '/^[^\s@<>()",;:\\\\[\]]{1,64}@[a-z0-9-]{1,63}(\.[a-z0-9-]{1,63}){1,8}$/iDu';
  const CHECK = '/^(\d{13,15})\.([0-9a-f]{32})\.([0-9a-f]{64}):(\d{1,12})$/D';
  // how long an answer to each type can be
  const LONGEST = ['text' => 1000, 'email' => 254, 'textarea' => 10000, 'select' => 200, 'radio' => 200, 'checkbox' => 5, 'number' => 20, 'date' => 10];
  const EDITED = ['title', 'description', 'fields', 'from', 'submitLabel', 'confirmation', 'open', 'keepDays'];
  const MAX_FORMS = 200;
  const MAX_FIELDS = 60;
  const MAX_OPTIONS = 100;
  const MAX_KEPT = 5000;      // submissions a site keeps; they are one file
  const MAX_SIZE = 20000;     // characters in one submission
  const MAX_HOURLY = 500;     // submissions a site takes in an hour
  const BITS = 16;            // how much work the quiet check is: about 65,000 hashes, under a second in most browsers
  const LASTS = 7200000;      // how long someone has to send after the check was handed out
  const PAGE = 25;
  const AGAIN = 'This form was open for a while. Please send it again.';

  private function bad($status, $error, $more = []) { return ['status' => $status, 'body' => ['error' => $error] + $more]; }
  // Security (kept nowhere else): what is private, or good once, is not stored by a browser or anything in between
  private function fresh200($body) { return ['status' => 200, 'headers' => ['cache-control' => 'private, no-store'], 'body' => $body]; }
  // as JavaScript writes and trims it
  private function text($v) {
    if (is_float($v)) { $v = json_encode($v); }
    return is_string($v) || is_int($v) ? preg_replace('/^[\s\x{FEFF}]+|[\s\x{FEFF}]+$/u', '', mb_scrub((string) $v, 'UTF-8')) : '';
  }
  private function lower($v) { return mb_strtolower((string) $v, 'UTF-8'); }
  private function size($v) { return mb_strlen($v, 'UTF-8'); }
  private function cut($v, $most) { return mb_substr($v, 0, $most, 'UTF-8'); }
  private function isEditor($user) { return is_array($user) && (bool) array_intersect(['admin', 'editor'], $user['roles'] ?? []); }
  /**
   * Email the addresses in the settings that something was sent (ctx->mail, spec/13 section 4b).
   * Security (private): the message says which form and page, never who sent it or what they said; that stays on the site.
   */
  private function tell($ctx, $form, $page) {
    if ($this->text($ctx->settings['notify'] ?? '') === '' || !isset($ctx->mail)) { return; }
    try {
      $at = $page && is_string($page['slug'] ?? null) && $page['slug'] !== '' ? $ctx->mail->link($page['slug']) : '';
      $title = $this->inLine($form['title']);
      $lines = [$page ? $ctx->mail->text('onPage', ['form' => $title, 'page' => $this->inLine($this->text($page['title'] ?? null) ?: $page['id'])]) : $ctx->mail->text('noPage', ['form' => $title])];
      if ($at !== '') { $lines[] = $at; }
      array_push($lines, '', $ctx->mail->text('read'), $ctx->mail->link(), '', $ctx->mail->text('answers'), '', $ctx->mail->text('why'));
      $r = $ctx->mail->send(['to' => ['setting' => 'notify'], 'subject' => $ctx->mail->text('subject', ['form' => $title]), 'text' => implode("\n", $lines)]);
      if (!empty($r['reason'])) { $ctx->log->warn("nobody was emailed about a submission ({$r['reason']})"); }
    } catch (\Throwable $e) {
      // it is kept by now: the person who sent it is never told it failed
      $ctx->log->warn('nobody was emailed about a submission: ' . $e->getMessage());
    }
  }
  /** Plain text: one kind of line break, no control characters. Markup is kept as the text it is. */
  private function clean($v) { return $this->text(is_string($v) ? preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', preg_replace('/\r\n?/', "\n", $v)) : $v); }
  /** Someone else's words on one line of a message, and not too many of them. */
  private function inLine($v) { return $this->cut(preg_replace('/(?:[\x00-\x20\x7F]|\x{2028}|\x{2029})+/u', ' ', $v), 60); }
  private function isDay($v) { return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) === 1 && (int) $m[1] > 0 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]); }
  private function isoOf($ms) { return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000); }
  private function msOf($iso) { $at = strtotime((string) $iso); return $at === false ? 0 : $at * 1000 + (int) substr((string) $iso, 20, 3); }
  private function isList($v) { return is_array($v) && array_is_list($v); }

  // ---- a form as it is kept ----
  /** The form, cleaned, or a message saying what is wrong with it. Every writer and every shipped form goes through here. */
  private function checked($record) {
    $no = function ($message) { return ['form' => null, 'message' => $message]; };
    $r = is_array($record) ? $record : [];
    $title = $this->clean($r['title'] ?? null);
    if ($title === '') { return $no('A form needs a title'); }
    if ($this->size($title) > 200) { return $no('A title is at most 200 characters'); }
    $from = $this->text($r['from'] ?? null);
    $from = $from === '' ? 'contact' : $from;
    if (!in_array($from, ['contact', 'anonymous', 'signed-in'], true)) { return $no('Choose who submissions are from: contact, anonymous or signed-in'); }
    $given = $r['fields'] ?? [];
    if (!$this->isList($given) || count($given) > self::MAX_FIELDS) { return $no('A form has at most ' . self::MAX_FIELDS . ' questions'); }
    $next = is_int($r['next'] ?? null) && $r['next'] > 0 && $r['next'] < 10000 ? $r['next'] : 1;
    $nameOf = function ($f) { $n = is_array($f) ? $this->text($f['name'] ?? null) : ''; return preg_match(self::NAME, $n) ? $n : ''; };
    foreach ($given as $f) { if ($nameOf($f) !== '') { $next = max($next, (int) substr($nameOf($f), 1) + 1); } }
    $fields = [];
    foreach ($given as $f) {
      $f = is_array($f) ? $f : [];
      $type = $this->text($f['type'] ?? null);
      if (!isset(self::LONGEST[$type])) { return $no('Choose what kind of answer each question takes'); }
      $label = $this->clean($f['label'] ?? null);
      if ($label === '') { return $no('Every question needs its words'); }
      if ($this->size($label) > 300) { return $no('A question is at most 300 characters'); }
      $field = ['name' => $nameOf($f) !== '' ? $nameOf($f) : 'f' . $next++, 'type' => $type, 'label' => $label, 'help' => $this->cut($this->clean($f['help'] ?? null), 500), 'required' => ($f['required'] ?? null) === true];
      if (in_array($field['name'], array_column($fields, 'name'), true)) { return $no('Two questions have the same name'); }
      $short = $this->cut($label, 60);
      if ($type === 'select' || $type === 'radio') {
        $options = array_values(array_unique(array_filter(array_map([$this, 'clean'], $this->isList($f['options'] ?? null) ? $f['options'] : []), function ($o) { return $o !== ''; }), SORT_STRING));
        if (!$options) { return $no("\"$short\" needs at least one choice"); }
        $long = array_filter($options, function ($o) { return $this->size($o) > 200; });
        if (count($options) > self::MAX_OPTIONS || $long) { return $no("\"$short\" can have " . self::MAX_OPTIONS . ' choices of 200 characters'); }
        $field['options'] = $options;
      }
      if ($type === 'number') {
        foreach (['min', 'max'] as $k) {
          $v = $this->text($f[$k] ?? null);
          if ($v === '') { continue; }
          if (!preg_match(self::NUMBER, $v)) { return $no("\"$short\" has a limit that is not a number"); }
          $field[$k] = $this->number($v);
        }
        if (isset($field['min'], $field['max']) && $field['min'] > $field['max']) { return $no("\"$short\" has a lowest number above its highest"); }
      }
      $fields[] = $field;
    }
    $names = array_column($fields, 'name');
    $retired = [];
    foreach ($this->isList($r['retired'] ?? null) ? $r['retired'] : [] as $f) {
      if ($nameOf($f) !== '' && is_string($f['type'] ?? null) && isset(self::LONGEST[$f['type']]) && !in_array($f['name'], $names, true)) { $retired[] = ['name' => $f['name'], 'type' => $f['type'], 'label' => $this->cut($this->clean($f['label'] ?? null), 300)]; }
    }
    $retired = array_slice($retired, -200);
    foreach ($retired as $f) { $next = max($next, (int) substr($f['name'], 1) + 1); }
    if ($from === 'anonymous' && !$fields) { return $no('Add a question first'); }
    $days = $this->text($r['keepDays'] ?? null);
    $days = $days === '' ? '0' : $days;
    if (!preg_match('/^\d{1,4}$/D', $days) || (int) $days > 3650) { return $no('Days to keep submissions is a whole number up to 3650, or 0 to keep them'); }
    return ['message' => null, 'form' => ['uuid' => $this->text($r['uuid'] ?? null), 'title' => $title, 'description' => $this->cut($this->clean($r['description'] ?? null), 2000), 'fields' => $fields, 'from' => $from, 'submitLabel' => $this->cut($this->clean($r['submitLabel'] ?? null), 60), 'confirmation' => $this->cut($this->clean($r['confirmation'] ?? null), 2000), 'open' => ($r['open'] ?? null) !== false, 'keepDays' => (int) $days, 'next' => $next, 'retired' => $retired]];
  }
  /** A number the way JSON writes it: 3 for "3" and for "3.0". */
  private function number($v) { $n = $v + 0; return is_float($n) && floor($n) === $n && abs($n) < 1e15 ? (int) $n : $n; }
  /** The form with this uuid, stored or shipped, or null. A shipped one that is not valid is as good as missing. */
  private function find($ctx, $id) {
    $uuid = $this->lower($this->text($id));
    $record = preg_match(self::UUID, $uuid) ? $ctx->entities->get('form', $uuid) : null;
    if (!$record) { return null; }
    $c = $this->checked($record);
    if (!$c['form']) { $ctx->log->warn("form $uuid is left out: {$c['message']}"); return null; }
    return $c['form'] + (!empty($record['shipped']) ? ['shipped' => $record['shipped']] : []);
  }
  /** Every form there is, by title. */
  private function allForms($ctx) {
    $out = [];
    foreach ($ctx->entities->list('form') as $r) {
      $form = $this->checked($r)['form'];
      if ($form) { $out[] = $form + (!empty($r['shipped']) ? ['shipped' => $r['shipped']] : []); }
    }
    usort($out, function ($a, $b) { return strcmp($this->lower($a['title']), $this->lower($b['title'])) ?: strcmp($a['uuid'], $b['uuid']); });
    return $out;
  }
  private function answer($r) {
    if (!empty($r['veto'])) { return $this->bad($r['veto']['status'] ?? 409, $r['veto']['message']); }
    return !empty($r['conflict']) ? $this->bad(409, 'Someone else changed this form; open it again') : ['form' => $this->checked($r['record'])['form']];
  }
  private function named($fields) { return array_map(function ($f) { return ['name' => $f['name'], 'type' => $f['type'], 'label' => $f['label']]; }, $fields); }
  /** Save what a request sent on top of what is there. A question taken off is remembered, so its answers still make sense. */
  private function save($ctx, $base, $body) {
    $sent = is_array($body) ? $body : [];
    $next = $base;
    unset($next['shipped']);
    foreach (self::EDITED as $k) { if (array_key_exists($k, $sent)) { $next[$k] = $sent[$k]; } }
    $kept = array_map(function ($f) { return $this->text(is_array($f) ? $f['name'] ?? null : null); }, is_array($next['fields'] ?? null) ? $next['fields'] : []);
    $gone = array_filter($base['fields'] ?? [], function ($f) use ($kept) { return !in_array($f['name'], $kept, true); });
    $next['retired'] = array_merge($base['retired'] ?? [], $this->named(array_values($gone)));
    $c = $this->checked($next);
    return $c['form'] ? $this->answer($ctx->entities->save('form', $c['form'])) : $this->bad(422, $c['message']);
  }
  private function siteOf($ctx) { return (array) $ctx->site + ['knowsVisitors' => false]; }
  private function isPrivate($ctx) { $site = $ctx->entities->get('site') ?: []; return in_array($site['metadata']['site']['settings']['private'] ?? null, [true, 'true'], true); }
  /** The form a page may show: none on a private site to someone nobody has signed in. */
  private function forPage($ctx, $id) { return !$ctx->user && !$ctx->visitor && $this->isPrivate($ctx) ? null : $this->find($ctx, $id); }
  /** The uuids a page's content embeds. */
  private function embedded($content) {
    if (!str_contains((string) $content, '<forms-form') || !preg_match_all('/<forms-form\b[^>]*?\sform=["\']?([0-9a-fA-F]{8}-[0-9a-fA-F-]{27})/', (string) $content, $m)) { return []; }
    return array_map([$this, 'lower'], $m[1]);
  }
  private function uuid() {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
  }

  // ---- what people sent ----
  private function listOf($stored) { return $this->isList($stored) ? array_values(array_filter($stored, 'is_array')) : []; }
  /** Without what is older than its form keeps. */
  private function fresh($list, $forms, $now) {
    $days = array_filter(array_column($forms, 'keepDays', 'uuid'));
    return array_values(array_filter($list, function ($s) use ($days, $now) { return !isset($days[$s['form']]) || $this->msOf($s['at']) >= $now - $days[$s['form']] * self::DAY; }));
  }
  private function kept($ctx, $forms) { return $this->fresh($this->listOf($ctx->storage->read('submissions')), $forms, $ctx->now()); }
  /** Change what is kept, as one step, and let go of what has expired on the way. */
  private function change($ctx, $forms, $fn) { $ctx->storage->update('submissions', function ($stored) use ($ctx, $forms, $fn) { return $fn($this->fresh($this->listOf($stored), $forms, $ctx->now())); }); }
  private function shown($value) { return $value === true ? 'Yes' : ($value === false ? 'No' : $this->text($value)); }
  /** The questions a form's submissions answer, those taken off last. */
  private function questions($form) { return $this->named(array_merge($form['fields'], $form['retired'])); }
  /** What a submission is called in a list: who sent it, or how its first answer starts. */
  private function nameOf($s, $form) {
    if (($s['name'] ?? '') !== '') { return $s['name']; }
    foreach ($this->questions($form) as $q) {
      $v = $q['type'] === 'checkbox' ? '' : $this->shown($s['values'][$q['name']] ?? null);
      if ($v !== '') { return $this->cut(preg_replace('/\s+/u', ' ', $v), 80); }
    }
    return '#' . substr((string) $s['id'], 1);
  }
  // ---- bringing in what another system kept ----
  /** A moment as it is kept, or '' for anything that is not one. */
  private function moment($v) { return preg_match('/^(\d{4}-\d{2}-\d{2})T([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(?:\.(\d{3}))?Z$/D', $this->text($v), $m) && $this->isDay($m[1]) ? "{$m[1]}T{$m[2]}:{$m[3]}:{$m[4]}." . ($m[5] ?? '000') . 'Z' : ''; }
  /** An old answer: as its question keeps it when it can be, or else as the words it was. What somebody said is never dropped for its form. */
  private function oldValue($field, $given) {
    if ($field['type'] === 'checkbox') { return $given === true || $given === 'true' ? true : ($given === false || $given === 'false' ? false : null); }
    $value = $this->clean(is_string($given) || is_int($given) || is_float($given) ? $given : '');
    if ($value === '') { return null; }
    return $field['type'] === 'number' && preg_match(self::NUMBER, $value) ? $this->number($value) : $this->cut($value, max(1000, self::LONGEST[$field['type']]));
  }
  /** A submission from an import as it will be kept, or null. An account is never taken from a file: only the site's sign-in gives one. */
  private function oldSubmission($s, $form) {
    $at = is_array($s) ? $this->moment($s['at'] ?? null) : '';
    if (!$form || $at === '' || !preg_match('/^i[0-9a-f]{12,40}$/D', $this->text($s['id'] ?? null))) { return null; }
    $given = is_array($s['values'] ?? null) ? $s['values'] : [];
    $values = [];
    foreach ($this->questions($form) as $f) { $v = $this->oldValue($f, $given[$f['name']] ?? null); if ($v !== null) { $values[$f['name']] = $v; } }
    $who = [];
    foreach (['name' => 1000, 'email' => 254] as $k => $most) { $v = $this->cut(str_replace("\n", ' ', $this->clean($s[$k] ?? null)), $most); if ($v !== '') { $who[$k] = $v; } }
    return $values || $who ? ['id' => $this->text($s['id']), 'form' => $form['uuid'], 'at' => $at, 'page' => '', 'pageTitle' => $this->cut(str_replace("\n", ' ', $this->clean($s['pageTitle'] ?? null)), 200)] + $who + ['values' => $values] : null;
  }
  private function newest($list) {
    $at = 0;
    $keyed = array_map(function ($s) use (&$at) { return ['s' => $s, 'at' => $at++]; }, $list);
    usort($keyed, function ($a, $b) { return strcmp($b['s']['at'], $a['s']['at']) ?: $b['at'] <=> $a['at']; });
    return array_column($keyed, 's');
  }
  /** One answer: its value, or what is wrong with it as a word the block has a sentence for. */
  private function valueOf($field, $given) {
    if ($field['type'] === 'checkbox') {
      $on = $given === true || $given === 'true';
      return !empty($field['required']) && !$on ? ['problem' => 'required'] : ['value' => $on];
    }
    if ($given !== null && !is_string($given) && !is_int($given) && !is_float($given)) { return ['problem' => 'invalid']; }
    $value = $this->clean($given);
    if ($value === '') { return !empty($field['required']) ? ['problem' => 'required'] : []; }
    if ($this->size($value) > self::LONGEST[$field['type']]) { return ['problem' => 'long']; }
    if ($field['type'] === 'email') { return preg_match(self::EMAIL, $value) ? ['value' => $value] : ['problem' => 'email']; }
    if ($field['type'] === 'date') { return $this->isDay($value) ? ['value' => $value] : ['problem' => 'date']; }
    if ($field['type'] === 'number') {
      if (!preg_match(self::NUMBER, $value)) { return ['problem' => 'number']; }
      $n = $this->number($value);
      return (isset($field['min']) && $n < $field['min']) || (isset($field['max']) && $n > $field['max']) ? ['problem' => 'range'] : ['value' => $n];
    }
    if (isset($field['options'])) { return in_array($value, $field['options'], true) ? ['value' => $value] : ['problem' => 'invalid']; }
    return ['value' => $value];
  }

  // ---- the quiet check ----
  // Security (quiet check): a submission carries proof of a little work done in the browser. The server hands out a signed
  // value tied to one form; it expires, and it is good for one submission. Nothing about the browser is in it.
  private function signed($key, $form, $expires, $nonce) { return hash_hmac('sha256', "$form|$expires|$nonce", $key); }
  /** The key it is signed with, made the first time it is needed. */
  private function keyOf($ctx) {
    $stored = $ctx->storage->read('guard');
    if (is_array($stored) && $this->text($stored['key'] ?? null) !== '') { return $stored['key']; }
    $key = '';
    $ctx->storage->update('guard', function ($now) use (&$key) {
      $g = is_array($now) ? $now : [];
      $key = $this->text($g['key'] ?? null) ?: bin2hex(random_bytes(32));
      return array_merge($g, ['key' => $key]);
    });
    return $key;
  }
  /** The nonce of a check that is ours, still good and worked out; '' for any other. */
  private function proven($check, $key, $form, $now) {
    if (!is_string($check) || !preg_match(self::CHECK, $check, $m) || (int) $m[1] <= $now || (int) $m[1] > $now + self::LASTS) { return ''; }
    if (!hash_equals($this->signed($key, $form, $m[1], $m[2]), $m[3])) { return ''; }
    return unpack('N', hash('sha256', $check, true))[1] >> (32 - self::BITS) === 0 ? $m[2] : '';
  }
  /** Take a number for a submission, once per check and no more than the hour allows. */
  private function take($ctx, $nonce, $expires) {
    $now = $ctx->now();
    $took = ['full' => true];
    $ctx->storage->update('guard', function ($stored) use (&$took, $now, $nonce, $expires) {
      $g = is_array($stored) ? $stored : [];
      $used = array_filter(is_array($g['used'] ?? null) ? $g['used'] : [], function ($until) use ($now) { return $until > $now; });
      if (isset($used[$nonce])) { $took = ['again' => true]; return $g; }
      if (!is_int($g['since'] ?? null) || $now - $g['since'] >= self::HOUR) { $g['since'] = $now; $g['count'] = 0; }
      if ($g['count'] >= self::MAX_HOURLY) { return $g; }
      $g['count'] += 1;
      $g['seq'] = (is_int($g['seq'] ?? null) ? $g['seq'] : 0) + 1;
      $used[$nonce] = $expires;
      $took = ['id' => "s{$g['seq']}"];
      return array_merge($g, ['used' => $used]);
    });
    return $took;
  }
  /** The host part of an Origin header or of the site's address. */
  private function hostOf($url) { return preg_match('~^[a-z][a-z0-9+.-]*://([^/?#]*)~i', (string) $url, $m) ? $this->lower($m[1]) : ''; }
  /** One row of a spreadsheet. A cell that starts like a formula is kept from being one. */
  private function row($cells) {
    return implode(',', array_map(function ($c) {
      $v = $this->shown($c);
      if (preg_match('/^[=+\-@\t]/', $v) && !preg_match(self::NUMBER, $v)) { $v = "'$v"; }
      return preg_match('/[",\n]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
    }, $cells)) . "\r\n";
  }
  private function guard($ctx) {
    $c = $this->checked($ctx->subject);
    return $c['form'] ? array_merge($ctx->subject, $c['form']) : $ctx->veto($c['message'], 422);
  }
  private function notYours() { return $this->bad(403, 'Only site editors can read submissions'); }

  /**
   * Implements operation formsList.
   *
   * Every form by title, the site's own and those plugins ship, with how many submissions each has.
   *
   * @param object $ctx
   * @return array
   */
  public function formsList($ctx) {
    $forms = $this->allForms($ctx);
    $list = $this->isEditor($ctx->user) ? $this->kept($ctx, $forms) : [];
    $counts = array_count_values(array_column($list, 'form'));
    return ['forms' => array_map(function ($f) use ($counts) { return $f + ['submissions' => $counts[$f['uuid']] ?? 0]; }, $forms), 'kept' => count($list), 'most' => self::MAX_KEPT, 'knowsVisitors' => $this->siteOf($ctx)['knowsVisitors'] === true];
  }
  /**
   * Implements operation formsGet.
   *
   * One form, and the pages that show it, so someone about to change or delete it knows where it is used.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function formsGet($ctx, $req) {
    $form = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$form) { return $this->bad(404, 'No such form'); }
    $pages = [];
    foreach ($ctx->entities->list('page') as $p) {
      if (in_array($form['uuid'], $this->embedded($p['content'] ?? ''), true)) { $title = $this->text($p['title'] ?? null); $pages[] = ['id' => $p['id'], 'title' => $title !== '' ? $title : $p['id']]; }
    }
    return ['form' => $form, 'pages' => $pages];
  }
  /**
   * Implements operation formsCreate.
   *
   * Saves a new form after checking it.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function formsCreate($ctx, $req) {
    if (count($ctx->entities->list('form')) >= self::MAX_FORMS) { return $this->bad(422, 'A site keeps at most ' . self::MAX_FORMS . ' forms'); }
    return $this->save($ctx, ['uuid' => $this->uuid()], $req['body'] ?? []);
  }
  /**
   * Implements operation formsImport.
   *
   * Brings in forms and what people sent with them from a file another system's were written to (`hax port records --to forms`). What is here already stays as it is, so a file can be sent twice. Nobody is emailed and no hook runs for an old submission.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function formsImport($ctx, $req) {
    if (!$this->isEditor($ctx->user)) { return $this->notYours(); }
    $b = is_array($req['body'] ?? null) ? $req['body'] : [];
    $given = is_array($b['records'] ?? null) ? $b['records'] : [];
    $sent = ['form' => $this->isList($given['form'] ?? null) ? $given['form'] : [], 'submission' => $this->isList($given['submission'] ?? null) ? $given['submission'] : []];
    if (($b['plugin'] ?? null) !== 'forms' || (!$sent['form'] && !$sent['submission'])) { return $this->bad(422, 'That is not a file of forms'); }
    $added = ['added' => 0, 'there' => 0];
    $refused = [];
    $have = array_column($this->allForms($ctx), null, 'uuid');
    $room = self::MAX_FORMS - count($ctx->entities->list('form'));
    foreach ($sent['form'] as $r) {
      $r = is_array($r) ? $r : [];
      $uuid = $this->lower($this->text($r['uuid'] ?? null));
      if (isset($have[$uuid])) { $added['there'] += 1; continue; }
      $c = preg_match(self::UUID, $uuid) ? $this->checked(array_intersect_key($r, array_flip(self::EDITED)) + ['uuid' => $uuid]) : ['form' => null, 'message' => 'It has no id'];
      $wrong = $c['message'] ?: ($room < 1 ? 'A site keeps at most ' . self::MAX_FORMS . ' forms' : '');
      $r2 = $wrong ? null : $this->answer($ctx->entities->save('form', $c['form']));
      if (!$r2 || empty($r2['form'])) { $refused[] = ['title' => $this->cut($this->clean($r['title'] ?? null), 200), 'error' => $wrong ?: $r2['body']['error']]; continue; }
      $have[$uuid] = $r2['form'];
      $room -= 1;
      $added['added'] += 1;
    }
    $old = array_map(function ($s) use ($have) { return $this->oldSubmission($s, is_array($s) ? $have[$this->lower($this->text($s['form'] ?? null))] ?? null : null); }, $sent['submission']);
    $read = array_values(array_filter($old));
    $unread = count($old) - count($read);
    if ($unread) { $refused[] = ['title' => '', 'error' => "$unread submissions could not be read or are for a form that is not here"]; }
    $forms = array_values($have);
    $noRoom = 0;
    $sentIn = ['added' => 0, 'there' => 0];
    $this->change($ctx, $forms, function ($list) use ($ctx, $forms, $read, &$noRoom, &$sentIn) {
      $ids = array_fill_keys(array_column($list, 'id'), true);
      $noRoom = 0;
      $sentIn = ['added' => 0, 'there' => 0];
      // older than its form keeps them: it would be gone by the morning
      foreach ($this->fresh($read, $forms, $ctx->now()) as $s) {
        if (isset($ids[$s['id']])) { $sentIn['there'] += 1; continue; }
        if (count($list) >= self::MAX_KEPT) { $noRoom += 1; continue; }
        $ids[$s['id']] = true;
        $list[] = $s;
        $sentIn['added'] += 1;
      }
      return $list;
    });
    return $this->fresh200(['forms' => $added, 'submissions' => $sentIn, 'noRoom' => $noRoom, 'refused' => array_slice($refused, 0, 50)]);
  }
  /**
   * Implements operation formsUpdate.
   *
   * Changes one of the site's own forms; every page that shows it follows. A shipped form is refused.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function formsUpdate($ctx, $req) {
    $form = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$form) { return $this->bad(404, 'No such form'); }
    if (!empty($form['shipped'])) { return $this->bad(409, "This form comes with {$form['shipped']['title']} and is read-only; make a copy to change it"); }
    return $this->save($ctx, $form, $req['body'] ?? []);
  }
  /**
   * Implements operation formsDelete.
   *
   * Deletes one of the site's own forms and everything people sent with it.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function formsDelete($ctx, $req) {
    $form = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$form) { return $this->bad(404, 'No such form'); }
    if (!empty($form['shipped'])) { return $this->bad(409, "This form comes with {$form['shipped']['title']} and is read-only"); }
    $r = $ctx->entities->delete('form', $form['uuid']);
    return is_array($r) && !empty($r['veto']) ? $this->bad($r['veto']['status'] ?? 409, $r['veto']['message']) : ['deleted' => $form['uuid']];
  }
  /**
   * Implements operation formsCopy.
   *
   * Saves a form's questions and settings under a new uuid as the site's own, which is how a shipped form is changed. Submissions stay with the original.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function formsCopy($ctx, $req) {
    $from = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$from) { return $this->bad(404, 'No such form'); }
    $title = $this->text($req['body']['title'] ?? null);
    return $this->save($ctx, array_merge($from, ['uuid' => $this->uuid(), 'retired' => [], 'next' => 1, 'title' => $title !== '' ? $title : $this->cut($from['title'], 190) . ' (copy)']), []);
  }
  /**
   * Implements operation formsShow.
   *
   * What a page needs to draw a form. A private site answers only someone signed in; a form that is not there is a 404 that names no plugin. A form from the person signed in tells them the name it will keep, or that they have to sign in.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function formsShow($ctx, $req) {
    $form = $this->forPage($ctx, $req['params']['id'] ?? '');
    if (!$form) { return $this->bad(404, 'Nothing to show'); }
    $signIn = $form['from'] === 'signed-in' && !$ctx->visitor;
    $who = $form['from'] !== 'signed-in' ? [] : ($signIn ? ['signIn' => true] : ['sentAs' => $ctx->visitor['displayName']]);
    return ['form' => ['uuid' => $form['uuid'], 'title' => $form['title'], 'description' => $form['description'], 'fields' => $form['open'] && !$signIn ? $form['fields'] : [], 'from' => $form['from'], 'submitLabel' => $form['submitLabel'], 'confirmation' => $form['confirmation'], 'open' => $form['open']] + $who];
  }
  /**
   * Implements operation formsCheck.
   *
   * Hands out the quiet check for one submission of a form: a signed value the browser finds a number for.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function formsCheck($ctx, $req) {
    $form = $this->forPage($ctx, $req['params']['id'] ?? '');
    if (!$form || !$form['open']) { return $this->bad(404, 'Nothing to show'); }
    $expires = $ctx->now() + self::LASTS;
    $nonce = bin2hex(random_bytes(16));
    return $this->fresh200(['check' => "$expires.$nonce." . $this->signed($this->keyOf($ctx), $form['uuid'], $expires, $nonce), 'bits' => self::BITS, 'lasts' => self::LASTS]);
  }
  /**
   * Implements operation formsSubmit.
   *
   * Takes what someone filled in: from this site only, held to the form's questions, with the quiet check done and the field people don't see left empty. What is wrong is said for each question, and nothing is kept then.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function formsSubmit($ctx, $req) {
    $b = is_array($req['body'] ?? null) ? $req['body'] : [];
    $headers = $req['headers'] ?? [];
    // Security (origin): another site can't post here from someone's browser
    $sent = $this->text($headers['origin'] ?? null);
    $origin = $this->hostOf($sent);
    if ($sent !== '' && $origin !== $this->hostOf($ctx->site->url ?? '') && $origin !== $this->lower($headers['host'] ?? '')) { return $this->bad(403, 'Cross-origin request denied'); }
    $form = $this->forPage($ctx, $req['params']['id'] ?? '');
    if (!$form) { return $this->bad(404, 'This form is no longer here'); }
    if (!$form['open']) { return $this->bad(409, 'This form is closed'); }
    // Security (signed in): the name comes from the site's sign-in, never from what was sent
    if ($form['from'] === 'signed-in' && !$ctx->visitor) { return $this->bad(401, 'unauthorized', ['code' => 'SIGN_IN_REQUIRED']); }
    // said out loud: a person whose browser filled it in must not think it was sent
    if ($this->text($b['website'] ?? null) !== '') { return $this->bad(422, 'This could not be sent. Reload the page and try again.'); }
    $given = is_array($b['values'] ?? null) ? $b['values'] : [];
    $problems = [];
    $values = [];
    $contact = $form['from'] === 'signed-in' ? ['name' => $ctx->visitor['displayName'], 'account' => $ctx->visitor['id']] : [];
    if ($form['from'] === 'contact') {
      foreach (['name' => 'text', 'email' => 'email'] as $name => $type) {
        $v = $this->valueOf(['type' => $type, 'required' => true], $b[$name] ?? null);
        if (isset($v['problem'])) { $problems[$name] = $v['problem']; } else { $contact[$name] = str_replace("\n", ' ', $v['value']); }
      }
    }
    $total = 0;
    foreach ($form['fields'] as $f) {
      $v = $this->valueOf($f, $given[$f['name']] ?? null);
      if (isset($v['problem'])) { $problems[$f['name']] = $v['problem']; }
      elseif (isset($v['value'])) { $values[$f['name']] = $v['value']; $total += $this->size(is_bool($v['value']) ? ($v['value'] ? 'true' : 'false') : (string) $v['value']); }
    }
    if ($problems) { return $this->bad(422, 'Some answers need another look', ['problems' => $problems]); }
    if ($total > self::MAX_SIZE) { return $this->bad(422, 'That is more than a form can take. Shorten your answers and try again.'); }
    $nonce = $this->proven($b['check'] ?? null, $this->keyOf($ctx), $form['uuid'], $ctx->now());
    if ($nonce === '') { return $this->bad(409, self::AGAIN, ['again' => true]); }
    $forms = $this->allForms($ctx);
    $full = $this->bad(503, "This form can't take any more right now. Please try again later.");
    if (count($this->kept($ctx, $forms)) >= self::MAX_KEPT) { return $full; }
    $page = is_string($b['page'] ?? null) && strlen($b['page']) <= 200 && $b['page'] !== '' ? $ctx->entities->get('page', $b['page']) : null;
    $answers = [];
    foreach ($form['fields'] as $f) { if (array_key_exists($f['name'], $values)) { $answers[] = ['name' => $f['name'], 'label' => $f['label'], 'type' => $f['type'], 'value' => $values[$f['name']]]; } }
    $subject = ['form' => ['uuid' => $form['uuid'], 'title' => $form['title']], 'page' => $page ? ['id' => $page['id'], 'title' => $this->text($page['title'] ?? null) ?: $page['id']] : null, 'name' => $contact['name'] ?? '', 'email' => $contact['email'] ?? '', 'account' => $contact['account'] ?? '', 'answers' => $answers];
    $before = $ctx->hooks->fire('forms.before.submit', $subject);
    if (!empty($before['veto'])) { return $this->bad($before['veto']['status'] ?? 422, $before['veto']['message']); }
    $took = $this->take($ctx, $nonce, (int) explode('.', $b['check'])[0]);
    if (!empty($took['again'])) { return $this->bad(409, self::AGAIN, ['again' => true]); }
    if (!empty($took['full'])) { return $this->bad(429, 'This form is very busy. Please try again later.'); }
    $item = ['id' => $took['id'], 'form' => $form['uuid'], 'at' => $this->isoOf($ctx->now()), 'page' => $subject['page']['id'] ?? '', 'pageTitle' => $subject['page']['title'] ?? ''] + $contact + ['values' => $values ?: (object) []];
    $stored = false;
    $this->change($ctx, $forms, function ($list) use (&$stored, $item) { $stored = count($list) < self::MAX_KEPT; return $stored ? array_merge($list, [$item]) : $list; });
    if (!$stored) { return $full; }
    $ctx->hooks->fire('forms.after.submit', ['id' => $item['id'], 'at' => $item['at']] + $subject);
    $this->tell($ctx, $form, $page);
    return ['received' => true];
  }
  /**
   * Implements operation formsSubmissions.
   *
   * What people sent with one form, newest first, a page at a time, with the questions they answered.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function formsSubmissions($ctx, $req) {
    if (!$this->isEditor($ctx->user)) { return $this->notYours(); }
    $form = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$form) { return $this->bad(404, 'No such form'); }
    $q = is_array($req['query'] ?? null) ? $req['query'] : [];
    $words = preg_split('/\s+/u', $this->cut($this->lower($this->text($q['q'] ?? null)), 200), -1, PREG_SPLIT_NO_EMPTY);
    $page = preg_match('/^[1-9]\d{0,5}$/D', $this->text($q['page'] ?? null)) ? (int) $this->text($q['page']) : 1;
    $asked = $this->questions($form);
    $found = $this->newest(array_values(array_filter($this->kept($ctx, $this->allForms($ctx)), function ($s) use ($form, $asked, $words) {
      if ($s['form'] !== $form['uuid']) { return false; }
      $hay = [$s['name'] ?? '', $s['email'] ?? '', $s['account'] ?? '', $s['pageTitle'] ?? ''];
      foreach ($asked as $f) { $hay[] = $this->shown($s['values'][$f['name']] ?? null); }
      $hay = $this->lower(implode(' ', $hay));
      foreach ($words as $w) { if (!str_contains($hay, $w)) { return false; } }
      return true;
    })));
    $items = array_map(function ($s) { $s['values'] = $s['values'] ?: (object) []; return $s; }, array_slice($found, ($page - 1) * self::PAGE, self::PAGE));
    return $this->fresh200(['form' => ['uuid' => $form['uuid'], 'title' => $form['title'], 'from' => $form['from']], 'questions' => $asked, 'items' => $items, 'total' => count($found), 'page' => $page, 'pageSize' => self::PAGE]);
  }
  /**
   * Implements operation formsSubmissionsDelete.
   *
   * Deletes submissions for good: the ones named, or with email or account everything that person sent with any form.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function formsSubmissionsDelete($ctx, $req) {
    if (!$this->isEditor($ctx->user)) { return $this->notYours(); }
    $b = is_array($req['body'] ?? null) ? $req['body'] : [];
    $ids = array_map([$this, 'text'], is_array($b['ids'] ?? null) ? $b['ids'] : []);
    $email = $this->lower($this->text($b['email'] ?? null));
    $account = $this->text($b['account'] ?? null);
    if (!$ids && $email === '' && $account === '') { return $this->bad(422, 'Say which submissions to delete'); }
    $forms = $this->allForms($ctx);
    $addresses = [];
    foreach ($forms as $f) { $addresses[$f['uuid']] = array_column(array_filter($this->questions($f), function ($q) { return $q['type'] === 'email'; }), 'name'); }
    $deleted = 0;
    $this->change($ctx, $forms, function ($list) use (&$deleted, $ids, $email, $account, $addresses) {
      $left = array_values(array_filter($list, function ($s) use ($ids, $email, $account, $addresses) {
        if (in_array($s['id'], $ids, true) || ($account !== '' && ($s['account'] ?? '') === $account)) { return false; }
        if ($email === '') { return true; }
        if ($this->lower($this->text($s['email'] ?? null)) === $email) { return false; }
        foreach ($addresses[$s['form']] ?? [] as $n) { if ($this->lower($this->text($s['values'][$n] ?? null)) === $email) { return false; } }
        return true;
      }));
      $deleted = count($list) - count($left);
      return $left;
    });
    return ['deleted' => $deleted];
  }
  /**
   * Implements operation formsExport.
   *
   * Everything sent with one form, oldest first, as a spreadsheet (CSV) or as JSON.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function formsExport($ctx, $req) {
    if (!$this->isEditor($ctx->user)) { return $this->notYours(); }
    $form = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$form) { return $this->bad(404, 'No such form'); }
    $asked = $this->questions($form);
    $items = array_reverse($this->newest(array_values(array_filter($this->kept($ctx, $this->allForms($ctx)), function ($s) use ($form) { return $s['form'] === $form['uuid']; }))));
    $file = trim(preg_replace('/[^a-z0-9]+/', '-', $this->lower($form['title'])), '-') ?: 'form';
    if ($this->text($req['query']['format'] ?? null) === 'json') {
      $all = array_map(function ($s) use ($form, $asked) {
        $answers = [];
        foreach ($asked as $f) { if (isset($s['values'][$f['name']])) { $answers[] = ['question' => $f['label'], 'answer' => $s['values'][$f['name']]]; } }
        return ['id' => $s['id'], 'sent' => $s['at'], 'page' => $s['pageTitle'] ?? ''] + ($form['from'] === 'contact' || ($s['email'] ?? '') !== '' ? ['name' => $s['name'] ?? '', 'email' => $s['email'] ?? ''] : []) + (($s['account'] ?? '') !== '' ? ['name' => $s['name'] ?? '', 'account' => $s['account']] : []) + ['answers' => $answers];
      }, $items);
      return $this->fresh200(['name' => "$file.json", 'type' => 'application/json', 'content' => json_encode(['form' => $form['title'], 'submissions' => $all], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE) . "\n"]);
    }
    $mail = $form['from'] === 'contact' || array_filter(array_column($items, 'email'));
    $accounts = $form['from'] === 'signed-in' || array_filter(array_column($items, 'account'));
    $heads = array_merge($mail || $accounts ? ['Name'] : [], $mail ? ['Email'] : [], $accounts ? ['Account'] : []);
    $whose = function ($s) use ($mail, $accounts) { return array_merge($mail || $accounts ? [$s['name'] ?? ''] : [], $mail ? [$s['email'] ?? ''] : [], $accounts ? [$s['account'] ?? ''] : []); };
    $content = $this->row(array_merge(['Sent', 'Page'], $heads, array_column($asked, 'label')));
    foreach ($items as $s) { $content .= $this->row(array_merge([$s['at'], $s['pageTitle'] ?? ''], $whose($s), array_map(function ($f) use ($s) { return $s['values'][$f['name']] ?? null; }, $asked))); }
    return $this->fresh200(['name' => "$file.csv", 'type' => 'text/csv', 'content' => $content]);
  }

  /**
   * Implements contract views.source, operation describe.
   *
   * Offers every submission as one private source, and each form's as one of its own with its questions as fields.
   *
   * @param object $ctx
   * @return array
   */
  public function viewsSourceDescribe($ctx) {
    $start = [['name' => 'title', 'title' => 'From', 'type' => 'text']];
    $end = [['name' => 'created', 'title' => 'Sent', 'type' => 'date'], ['name' => 'page', 'title' => 'Page', 'type' => 'text']];
    $email = [['name' => 'email', 'title' => 'Email', 'type' => 'text']];
    $account = [['name' => 'account', 'title' => 'Account', 'type' => 'text']];
    $sources = [['id' => 'submissions', 'title' => 'Form submissions', 'private' => true, 'fields' => array_merge($start, [['name' => 'form', 'title' => 'Form', 'type' => 'text']], $end, $email, $account)]];
    foreach ($this->allForms($ctx) as $f) {
      $own = array_map(function ($q) { return ['name' => $q['name'], 'title' => $this->cut($q['label'], 80), 'type' => in_array($q['type'], ['number', 'date'], true) ? $q['type'] : 'text']; }, $this->questions($f));
      $sources[] = ['id' => "f-{$f['uuid']}", 'title' => 'Form: ' . $this->cut($f['title'], 100), 'private' => true, 'fields' => array_merge($start, $end, $f['from'] === 'contact' ? $email : [], $f['from'] === 'signed-in' ? $account : [], $own)];
    }
    return ['title' => 'Forms', 'sources' => $sources];
  }
  /**
   * Implements contract views.source, operation records.
   *
   * What people sent, newest first. Views shows it only to people who can edit the site.
   *
   * @param object $ctx
   * @param array $input  { source }
   * @return array
   */
  public function viewsSourceRecords($ctx, $input = []) {
    $source = $this->text($input['source'] ?? null);
    $forms = $this->allForms($ctx);
    $byId = array_column($forms, null, 'uuid');
    $records = [];
    foreach ($this->newest($this->kept($ctx, $forms)) as $s) {
      $form = $byId[$s['form']] ?? null;
      if (!$form || ($source !== 'submissions' && $source !== "f-{$s['form']}")) { continue; }
      $record = ['id' => $s['id'], 'title' => $this->nameOf($s, $form), 'form' => $form['title'], 'created' => $s['at'], 'page' => $s['pageTitle'] ?? '', 'email' => $s['email'] ?? '', 'account' => $s['account'] ?? ''];
      foreach ($this->questions($form) as $q) { $v = $s['values'][$q['name']] ?? null; $record[$q['name']] = $q['type'] === 'number' ? $v : $this->shown($v); }
      $records[] = $record;
    }
    return ['records' => $records];
  }

  /**
   * Implements schedule prune.
   *
   * Deletes submissions older than their form keeps them.
   *
   * @param object $ctx
   * @return void
   */
  public function prune($ctx) { $this->change($ctx, $this->allForms($ctx), function ($list) { return $list; }); }

  /**
   * Implements hook entity.before.create.
   *
   * Holds every new form to the same rules, whoever writes it.
   *
   * @param object $ctx
   * @return array
   */
  public function entityBeforeCreate($ctx) { return $this->guard($ctx); }
  /**
   * Implements hook entity.before.update.
   *
   * Holds a changed form to the same rules as a new one.
   *
   * @param object $ctx
   * @return array
   */
  public function entityBeforeUpdate($ctx) { return $this->guard($ctx); }
  /**
   * Implements hook entity.after.delete.
   *
   * Deletes what people sent with the form.
   *
   * @param object $ctx
   * @return void
   */
  public function entityAfterDelete($ctx) {
    $uuid = $ctx->subject['uuid'] ?? '';
    $ctx->storage->update('submissions', function ($stored) use ($uuid) { return array_values(array_filter($this->listOf($stored), function ($s) use ($uuid) { return $s['form'] !== $uuid; })); });
  }
}
