<?php
// Quiz (PHP). Mirrors src/nodejs/index.js; both must answer the same.
// Security (answers): which answers are right is kept in the server's own store. The quiz record is public, and nothing a
// visitor can ask for says what is right unless the quiz is set to show it, after they answered.
// Security (results): the server grades. A score, a name or an account in a request is never read; who took a quiz comes from
// the site's sign-in ($ctx->visitor), and only people who can edit the site read the results.
class QuizPlugin {
  const DAY = 86400000;
  const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
  const NAME = '/^f[1-9]\d{0,3}$/D';
  const NUMBER = '/^-?\d{1,12}(\.\d{1,6})?$/D';
  const WHEN = '/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d(:[0-5]\d(\.\d{3})?)?Z$/D';
  const TYPES = ['radio', 'checkboxes', 'truefalse', 'number'];
  const PICKED = ['radio', 'checkboxes'];
  const YES = ['showTries', 'showOwn', 'showPassed', 'open'];      // on unless it says otherwise
  const NO = ['shuffle', 'showRight', 'showNotes', 'showCorrect']; // off unless it says otherwise
  const EDITED = ['title', 'description', 'fields', 'from', 'passMark', 'tries', 'validDays', 'opens', 'closes', 'submitLabel', 'passText', 'failText', 'showTries', 'showOwn', 'showPassed', 'open', 'shuffle', 'showRight', 'showNotes', 'showCorrect'];
  const MAX_QUIZZES = 200;
  const MAX_FIELDS = 100;
  const MAX_OPTIONS = 30;
  const MAX_KEPT = 20000;     // results a site keeps, one for each person and quiz; they are one file
  const PAGE = 25;

  private function bad($status, $error, $more = []) { return ['status' => $status, 'body' => ['error' => $error] + $more]; }
  // Security (kept nowhere else): what is private is not stored by a browser or anything in between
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
  /** Plain text: one kind of line break, no control characters. Markup is kept as the text it is. */
  private function clean($v) { return $this->text(is_string($v) ? preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', preg_replace('/\r\n?/', "\n", $v)) : $v); }
  private function isoOf($ms) { return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000); }
  private function msOf($iso) { $at = strtotime((string) $iso); return $at === false ? 0 : $at * 1000 + (int) substr((string) $iso, 20, 3); }
  private function isList($v) { return is_array($v) && array_is_list($v); }
  private function notYours() { return $this->bad(403, 'Only site editors can manage quizzes'); }

  // ---- a quiz as it is kept ----
  /** A whole number in a setting: what it is, or null when it is not one from least to most. Nothing given is the default. */
  private function whole($v, $least, $most, $start) {
    $t = $this->text($v);
    if ($t === '') { return $start; }
    return preg_match('/^\d{1,5}$/D', $t) && (int) $t >= $least && (int) $t <= $most ? (int) $t : null;
  }
  /** The quiz, cleaned, or a message saying what is wrong with it. Every writer goes through here, and no answer comes out. */
  private function checked($record) {
    $no = function ($message) { return ['quiz' => null, 'message' => $message]; };
    $r = is_array($record) ? $record : [];
    $title = $this->clean($r['title'] ?? null);
    if ($title === '') { return $no('A quiz needs a title'); }
    if ($this->size($title) > 200) { return $no('A title is at most 200 characters'); }
    $from = $this->text($r['from'] ?? null) ?: 'signed-in';
    if (!in_array($from, ['signed-in', 'anonymous'], true)) { return $no('Choose who a quiz is for: signed-in or anonymous'); }
    $given = $r['fields'] ?? [];
    if (!$this->isList($given) || count($given) > self::MAX_FIELDS) { return $no('A quiz has at most ' . self::MAX_FIELDS . ' questions'); }
    $next = is_int($r['next'] ?? null) && $r['next'] > 0 && $r['next'] < 10000 ? $r['next'] : 1;
    $nameOf = function ($f) { $n = is_array($f) ? $this->text($f['name'] ?? null) : ''; return preg_match(self::NAME, $n) ? $n : ''; };
    foreach ($given as $f) { if ($nameOf($f) !== '') { $next = max($next, (int) substr($nameOf($f), 1) + 1); } }
    $fields = [];
    foreach ($given as $f) {
      $f = is_array($f) ? $f : [];
      $type = $this->text($f['type'] ?? null);
      if (!in_array($type, self::TYPES, true)) { return $no('Choose what kind of answer each question takes'); }
      $label = $this->clean($f['label'] ?? null);
      if ($label === '') { return $no('Every question needs its words'); }
      if ($this->size($label) > 1000) { return $no('A question is at most 1000 characters'); }
      $short = $this->cut($label, 60);
      $points = $this->whole($f['points'] ?? null, 1, 100, 1);
      if ($points === null) { return $no("\"$short\" can be worth 1 to 100 points"); }
      $field = ['name' => $nameOf($f) !== '' ? $nameOf($f) : 'f' . $next++, 'type' => $type, 'label' => $label, 'help' => $this->cut($this->clean($f['help'] ?? null), 500), 'points' => $points];
      if (in_array($field['name'], array_column($fields, 'name'), true)) { return $no('Two questions have the same name'); }
      if (in_array($type, self::PICKED, true)) {
        $options = array_values(array_unique(array_filter(array_map([$this, 'clean'], $this->isList($f['options'] ?? null) ? $f['options'] : []), function ($o) { return $o !== ''; }), SORT_STRING));
        if (count($options) < 2) { return $no("\"$short\" needs at least two choices"); }
        if (count($options) > self::MAX_OPTIONS || array_filter($options, function ($o) { return $this->size($o) > 500; })) { return $no("\"$short\" can have " . self::MAX_OPTIONS . ' choices of 500 characters'); }
        $field['options'] = $options;
      }
      $fields[] = $field;
    }
    $passMark = $this->whole($r['passMark'] ?? null, 0, 100, 75);
    if ($passMark === null) { return $no('A passing score is 0 to 100'); }
    $tries = $this->whole($r['tries'] ?? null, 0, 100, 0);
    if ($tries === null) { return $no('Attempts are a whole number up to 100, or 0 for no limit'); }
    $validDays = $this->whole($r['validDays'] ?? null, 0, 3650, 0);
    if ($validDays === null) { return $no('Days a pass lasts is a whole number up to 3650, or 0 for always'); }
    $when = [];
    foreach (['opens', 'closes'] as $k) {
      $v = $this->text($r[$k] ?? null);
      if ($v !== '' && (!preg_match(self::WHEN, $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) { return $no('Write a date and time like 2027-01-15T14:00Z'); }
      $when[$k] = $v === '' ? '' : $this->isoOf($this->msOf($v));
    }
    if ($when['opens'] !== '' && $when['closes'] !== '' && strcmp($when['closes'], $when['opens']) <= 0) { return $no('A quiz closes after it opens'); }
    $quiz = ['uuid' => $this->text($r['uuid'] ?? null), 'title' => $title, 'description' => $this->cut($this->clean($r['description'] ?? null), 2000), 'fields' => $fields, 'from' => $from, 'passMark' => $passMark, 'tries' => $tries, 'validDays' => $validDays] + $when + ['submitLabel' => $this->cut($this->clean($r['submitLabel'] ?? null), 60), 'passText' => $this->cut($this->clean($r['passText'] ?? null), 2000), 'failText' => $this->cut($this->clean($r['failText'] ?? null), 2000)];
    foreach (self::YES as $k) { $quiz[$k] = ($r[$k] ?? null) !== false; }
    foreach (self::NO as $k) { $quiz[$k] = ($r[$k] ?? null) === true; }
    return ['message' => null, 'quiz' => $quiz + ['version' => is_int($r['version'] ?? null) && $r['version'] > 0 ? $r['version'] : 1, 'next' => $next]];
  }

  // ---- which answers are right ----
  /** A number the way JSON writes it: 3 for "3" and for "3.0". */
  private function number($v) { $n = $v + 0; return is_float($n) && floor($n) === $n && abs($n) < 1e15 ? (int) $n : $n; }
  /** A correct answer as it is kept: something the question can be answered with, or null while there is none. */
  private function rightOf($field, $given) {
    if ($field['type'] === 'checkboxes') {
      $picked = array_map([$this, 'clean'], $this->isList($given) ? $given : []);
      return array_values(array_filter($field['options'], function ($o) use ($picked) { return in_array($o, $picked, true); })) ?: null;
    }
    $value = $this->clean(is_bool($given) ? ($given ? 'true' : 'false') : $given);
    if ($field['type'] === 'radio') { return in_array($value, $field['options'], true) ? $value : null; }
    if ($field['type'] === 'truefalse') { return in_array($value, ['true', 'false'], true) ? $value : null; }
    return preg_match(self::NUMBER, $value) ? $this->number($value) : null;
  }
  /** The key for a quiz's questions: what was sent with them, else what is kept already. */
  private function keyFor($quiz, $given, $kept) {
    $key = [];
    foreach ($quiz['fields'] as $at => $f) {
      $sent = is_array($given) && is_array($given[$at] ?? null) ? $given[$at] : [];
      $old = is_array($kept[$f['name']] ?? null) ? $kept[$f['name']] : [];
      $key[$f['name']] = ['right' => $this->rightOf($f, array_key_exists('right', $sent) ? $sent['right'] : ($old['right'] ?? null)), 'note' => $this->cut($this->clean(array_key_exists('note', $sent) ? $sent['note'] : ($old['note'] ?? null)), 2000)];
    }
    return $key;
  }
  private function keysOf($ctx) { $k = $ctx->storage->read('keys'); return is_array($k) ? $k : []; }
  private function keyOf($keys, $uuid) { return is_array($keys[$uuid] ?? null) ? $keys[$uuid] : []; }
  private function hasRight($key, $f) { return isset($key[$f['name']]['right']); }
  /** A quiz can be taken once it has questions and each has a correct answer. */
  private function isReady($quiz, $key) {
    foreach ($quiz['fields'] as $f) { if (!$this->hasRight($key, $f)) { return false; } }
    return count($quiz['fields']) > 0;
  }
  /** A quiz for the person who edits it: with its answers. */
  private function withKey($quiz, $key) {
    $unanswered = 0;
    foreach ($quiz['fields'] as $at => $f) {
      $has = $this->hasRight($key, $f);
      if (!$has) { $unanswered++; }
      $quiz['fields'][$at] = $f + ['right' => $has ? $key[$f['name']]['right'] : ($f['type'] === 'checkboxes' ? [] : ''), 'note' => $this->text($key[$f['name']]['note'] ?? null)];
    }
    return $quiz + ['unanswered' => $unanswered];
  }
  /** The quiz with this uuid, or null. */
  private function find($ctx, $id) {
    $uuid = $this->lower($this->text($id));
    $record = preg_match(self::UUID, $uuid) ? $ctx->entities->get('quiz', $uuid) : null;
    return $record ? $this->checked($record)['quiz'] : null;
  }
  /** Every quiz there is, by title. */
  private function allQuizzes($ctx) {
    $out = array_values(array_filter(array_map(function ($r) { return $this->checked($r)['quiz']; }, $ctx->entities->list('quiz'))));
    usort($out, function ($a, $b) { return strcmp($this->lower($a['title']), $this->lower($b['title'])) ?: strcmp($a['uuid'], $b['uuid']); });
    return $out;
  }
  /** What a result depends on: when it changes, the quiz is another version. */
  private function graded($quiz, $key) {
    return json_encode([$quiz['passMark'], array_map(function ($f) use ($key) { return [$f['name'], $f['type'], $f['label'], $f['options'] ?? [], $f['points'], $this->hasRight($key, $f) ? $key[$f['name']]['right'] : null]; }, $quiz['fields'])]);
  }
  /** Save what a request sent on top of what is there: the questions in the record, the answers in the server's store. */
  private function save($ctx, $base, $kept, $body) {
    $sent = is_array($body) ? $body : [];
    $next = $base;
    foreach (self::EDITED as $k) { if (array_key_exists($k, $sent)) { $next[$k] = $sent[$k]; } }
    $c = $this->checked($next);
    if (!$c['quiz']) { return $this->bad(422, $c['message']); }
    $quiz = $c['quiz'];
    $key = $this->keyFor($quiz, $sent['fields'] ?? null, $kept);
    $before = !empty($base['version']) ? $this->checked($base)['quiz'] : null;
    if ($before && $this->graded($before, $kept) !== $this->graded($quiz, $key)) { $quiz['version'] = $before['version'] + 1; }
    $r = $ctx->entities->save('quiz', $quiz);
    if (!empty($r['veto'])) { return $this->bad($r['veto']['status'] ?? 409, $r['veto']['message']); }
    if (!empty($r['conflict'])) { return $this->bad(409, 'Someone else changed this quiz; open it again'); }
    $ctx->storage->update('keys', function ($now) use ($quiz, $key) { return array_merge(is_array($now) ? $now : [], [$quiz['uuid'] => $key]); });
    return $this->fresh200(['quiz' => $this->withKey($this->checked($r['record'])['quiz'], $key)]);
  }
  private function isPrivate($ctx) { $site = $ctx->entities->get('site') ?: []; return in_array($site['metadata']['site']['settings']['private'] ?? null, [true, 'true'], true); }
  /** The quiz a page may show: none on a private site to someone nobody has signed in. */
  private function forPage($ctx, $id) { return !$ctx->user && !$ctx->visitor && $this->isPrivate($ctx) ? null : $this->find($ctx, $id); }
  /** The uuids a page's content embeds. */
  private function embedded($content) {
    if (!str_contains((string) $content, '<quiz-form') || !preg_match_all('/<quiz-form\b[^>]*?\squiz=["\']?([0-9a-fA-F]{8}-[0-9a-fA-F-]{27})/', (string) $content, $m)) { return []; }
    return array_map([$this, 'lower'], $m[1]);
  }
  private function uuid() {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
  }

  // ---- how people did ----
  private function listOf($stored) { return $this->isList($stored) ? array_values(array_filter($stored, 'is_array')) : []; }
  private function idOf($quiz, $account) { return "{$quiz['uuid']}:$account"; }
  /** When a pass runs out, or '' when it does not. The quiz's setting counts for passes it already gave. */
  private function untilOf($s, $quiz) { return $s['passed'] && $quiz['validDays'] > 0 ? $this->isoOf($this->msOf($s['passedAt']) + $quiz['validDays'] * self::DAY) : ''; }
  private function isOver($s, $quiz, $now) { $until = $this->untilOf($s, $quiz); return $until !== '' && $this->msOf($until) <= $now; }
  private function statusOf($s, $quiz, $now) { return !$s['passed'] ? 'Not passed' : ($this->isOver($s, $quiz, $now) ? 'Expired' : 'Passed'); }
  /** Whether it takes answers now. */
  private function isOpen($quiz, $now) { return $quiz['open'] && ($quiz['opens'] === '' || $this->msOf($quiz['opens']) <= $now) && ($quiz['closes'] === '' || $this->msOf($quiz['closes']) > $now); }
  /** How many attempts count: a pass that ran out starts them again. */
  private function usedOf($s, $quiz, $now) { return !$s || $this->isOver($s, $quiz, $now) ? 0 : $s['tries']; }
  /** What someone is told about their own result. */
  private function mineOf($s, $quiz, $now) { return ['status' => $this->statusOf($s, $quiz, $now), 'score' => $s['score'], 'passedAt' => $s['passedAt'], 'until' => $this->untilOf($s, $quiz), 'used' => $this->usedOf($s, $quiz, $now)]; }
  /** One answer: its value, or what is wrong with it as a word the block has a sentence for. */
  private function valueOf($field, $given) {
    if ($field['type'] === 'checkboxes') {
      if ($given === null || $given === []) { return ['problem' => 'required']; }
      if (!$this->isList($given) || count($given) > self::MAX_OPTIONS) { return ['problem' => 'invalid']; }
      $picked = array_map([$this, 'clean'], $given);
      if (array_diff($picked, $field['options'])) { return ['problem' => 'invalid']; }
      return ['value' => array_values(array_filter($field['options'], function ($o) use ($picked) { return in_array($o, $picked, true); }))];
    }
    $value = $this->clean(is_bool($given) ? ($given ? 'true' : 'false') : $given);
    if ($value === '') { return ['problem' => 'required']; }
    if ($field['type'] === 'number') { return preg_match(self::NUMBER, $value) ? ['value' => $this->number($value)] : ['problem' => 'number']; }
    return in_array($value, $field['type'] === 'truefalse' ? ['true', 'false'] : $field['options'], true) ? ['value' => $value] : ['problem' => 'invalid'];
  }
  private function same($a, $b) { return is_array($a) || is_string($a) ? $a === $b : $a == $b; }
  /** The host part of an Origin header or of the site's address. */
  private function hostOf($url) { return preg_match('~^[a-z][a-z0-9+.-]*://([^/?#]*)~i', (string) $url, $m) ? $this->lower($m[1]) : ''; }
  private function newest($list) {
    $at = 0;
    $keyed = array_map(function ($s) use (&$at) { return ['s' => $s, 'at' => $at++]; }, $list);
    usort($keyed, function ($a, $b) { return strcmp($b['s']['at'], $a['s']['at']) ?: $b['at'] <=> $a['at']; });
    return array_column($keyed, 's');
  }
  /** entity.before.*: any writer's quiz is held to the same rules, and loses any answer sent with it. */
  private function guard($ctx) {
    $c = $this->checked($ctx->subject);
    return $c['quiz'] ? array_merge($ctx->subject, $c['quiz']) : $ctx->veto($c['message'], 422);
  }

  /**
   * Implements operation quizList.
   *
   * Every quiz by title with its answers, for the person who edits it, and how many people took and passed each.
   *
   * @param object $ctx
   * @return array
   */
  public function quizList($ctx) {
    if (!$this->isEditor($ctx->user)) { return $this->notYours(); }
    $keys = $this->keysOf($ctx);
    $list = $this->listOf($ctx->storage->read('records'));
    $now = $ctx->now();
    $quizzes = array_map(function ($q) use ($keys, $list, $now) {
      $its = array_filter($list, function ($s) use ($q) { return $s['quiz'] === $q['uuid']; });
      return $this->withKey($q, $this->keyOf($keys, $q['uuid'])) + ['results' => count($its), 'passed' => count(array_filter($its, function ($s) use ($q, $now) { return $this->statusOf($s, $q, $now) === 'Passed'; }))];
    }, $this->allQuizzes($ctx));
    return $this->fresh200(['quizzes' => $quizzes, 'kept' => count($list), 'most' => self::MAX_KEPT, 'knowsVisitors' => (((array) $ctx->site)['knowsVisitors'] ?? false) === true]);
  }
  /**
   * Implements operation quizGet.
   *
   * One quiz with its answers, and the pages that show it, so someone about to delete it knows where it is used.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function quizGet($ctx, $req) {
    if (!$this->isEditor($ctx->user)) { return $this->notYours(); }
    $quiz = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$quiz) { return $this->bad(404, 'No such quiz'); }
    $pages = [];
    foreach ($ctx->entities->list('page') as $p) { if (in_array($quiz['uuid'], $this->embedded($p['content'] ?? ''), true)) { $pages[] = ['id' => $p['id'], 'title' => $this->text($p['title'] ?? null) ?: $p['id']]; } }
    return $this->fresh200(['quiz' => $this->withKey($quiz, $this->keyOf($this->keysOf($ctx), $quiz['uuid'])), 'pages' => $pages]);
  }
  /**
   * Implements operation quizCreate.
   *
   * Saves a new quiz after checking it. Its answers go to the server's own store.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function quizCreate($ctx, $req) {
    if (!$this->isEditor($ctx->user)) { return $this->notYours(); }
    if (count($ctx->entities->list('quiz')) >= self::MAX_QUIZZES) { return $this->bad(422, 'A site keeps at most ' . self::MAX_QUIZZES . ' quizzes'); }
    return $this->save($ctx, ['uuid' => $this->uuid()], [], $req['body'] ?? null);
  }
  /**
   * Implements operation quizUpdate.
   *
   * Changes a quiz; every page that shows it follows. When what is graded changes it becomes another version, and results already kept stay as they are.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function quizUpdate($ctx, $req) {
    if (!$this->isEditor($ctx->user)) { return $this->notYours(); }
    $quiz = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$quiz) { return $this->bad(404, 'No such quiz'); }
    return $this->save($ctx, $quiz, $this->keyOf($this->keysOf($ctx), $quiz['uuid']), $req['body'] ?? null);
  }
  /**
   * Implements operation quizDelete.
   *
   * Deletes a quiz, its answers and every result it has. Pages that show it then show visitors nothing in its place.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function quizDelete($ctx, $req) {
    if (!$this->isEditor($ctx->user)) { return $this->notYours(); }
    $quiz = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$quiz) { return $this->bad(404, 'No such quiz'); }
    $r = $ctx->entities->delete('quiz', $quiz['uuid']);
    return !empty($r['veto']) ? $this->bad($r['veto']['status'] ?? 409, $r['veto']['message']) : ['deleted' => $quiz['uuid']];
  }
  /**
   * Implements operation quizCopy.
   *
   * Saves a quiz and its answers under a new uuid. Results stay with the original.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function quizCopy($ctx, $req) {
    if (!$this->isEditor($ctx->user)) { return $this->notYours(); }
    $quiz = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$quiz) { return $this->bad(404, 'No such quiz'); }
    $key = $this->keyOf($this->keysOf($ctx), $quiz['uuid']);
    unset($quiz['version']);
    $title = $this->text($req['body']['title'] ?? null);
    return $this->save($ctx, array_merge($quiz, ['uuid' => $this->uuid(), 'title' => $title !== '' ? $title : $this->cut($quiz['title'], 190) . ' (copy)']), $key, []);
  }
  /**
   * Implements operation quizShow.
   *
   * What a page needs to draw a quiz, and how the person signed in did on it. The questions come only when it can be taken; which answers are right never does.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function quizShow($ctx, $req) {
    $quiz = $this->forPage($ctx, $req['params']['id'] ?? '');
    if (!$quiz) { return $this->bad(404, 'Nothing to show'); }
    $now = $ctx->now();
    $named = $quiz['from'] === 'signed-in';
    $signIn = $named && !$ctx->visitor;
    $ready = $this->isReady($quiz, $this->keyOf($this->keysOf($ctx), $quiz['uuid']));
    $open = $this->isOpen($quiz, $now);
    $kept = null;
    if ($named && !$signIn) { foreach ($this->listOf($ctx->storage->read('records')) as $s) { if ($s['id'] === $this->idOf($quiz, $ctx->visitor['id'])) { $kept = $s; break; } } }
    $used = $this->usedOf($kept, $quiz, $now);
    $spent = $quiz['tries'] > 0 && $used >= $quiz['tries'];
    $out = [];
    foreach (['uuid', 'title', 'description', 'fields', 'from', 'passMark', 'tries', 'showTries', 'shuffle', 'submitLabel', 'opens', 'closes'] as $k) { $out[$k] = $quiz[$k]; }
    if (!$open || !$ready || $signIn || $spent) { $out['fields'] = []; }
    $out += ['open' => $open, 'ready' => $ready, 'spent' => $spent];
    if ($signIn) { $out['signIn'] = true; }
    elseif ($named) {
      $out += ['sentAs' => $ctx->visitor['displayName'], 'used' => $used];
      if ($kept && $quiz['showPassed'] && $kept['passed']) { $out['mine'] = $this->mineOf($kept, $quiz, $now); }
    }
    return ['quiz' => $out];
  }
  /**
   * Implements operation quizAnswer.
   *
   * Grades one attempt and, for a quiz for the person signed in, keeps how it went: one record for each person and quiz. A pass that still counts is never lost to a later attempt. What someone is told afterwards is what the quiz is set to show.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function quizAnswer($ctx, $req) {
    $b = is_array($req['body'] ?? null) ? $req['body'] : [];
    $headers = $req['headers'] ?? [];
    // Security (origin): another site can't post here from someone's browser
    $sent = $this->text($headers['origin'] ?? null);
    $origin = $this->hostOf($sent);
    if ($sent !== '' && $origin !== $this->hostOf($ctx->site->url ?? '') && $origin !== $this->lower($headers['host'] ?? '')) { return $this->bad(403, 'Cross-origin request denied'); }
    $quiz = $this->forPage($ctx, $req['params']['id'] ?? '');
    if (!$quiz) { return $this->bad(404, 'This quiz is no longer here'); }
    $now = $ctx->now();
    if (!$this->isOpen($quiz, $now)) { return $this->bad(409, 'This quiz is closed'); }
    $named = $quiz['from'] === 'signed-in';
    if ($named && !$ctx->visitor) { return $this->bad(401, 'unauthorized', ['code' => 'SIGN_IN_REQUIRED']); }
    $key = $this->keyOf($this->keysOf($ctx), $quiz['uuid']);
    if (!$this->isReady($quiz, $key)) { return $this->bad(409, 'This quiz is not ready yet'); }
    $given = is_array($b['values'] ?? null) ? $b['values'] : [];
    $problems = [];
    $values = [];
    foreach ($quiz['fields'] as $f) {
      $v = $this->valueOf($f, $given[$f['name']] ?? null);
      if (isset($v['problem'])) { $problems[$f['name']] = $v['problem']; } else { $values[$f['name']] = $v['value']; }
    }
    if ($problems) { return $this->bad(422, 'Some answers need another look', ['problems' => $problems]); }
    $points = 0;
    $of = 0;
    $questions = [];
    foreach ($quiz['fields'] as $f) {
      $k = $key[$f['name']];
      $good = $this->same($values[$f['name']], $k['right']);
      $of += $f['points'];
      if ($good) { $points += $f['points']; }
      $questions[] = ['name' => $f['name']] + ($quiz['showRight'] ? ['right' => $good] : []) + ($quiz['showNotes'] && $this->text($k['note'] ?? null) !== '' ? ['note' => $k['note']] : []) + ($quiz['showCorrect'] ? ['answer' => $k['right']] : []);
    }
    $passed = $points * 100 >= $quiz['passMark'] * $of;
    $score = intdiv($points * 100, $of);
    $mine = null;
    if ($named) {
      $visitor = $ctx->visitor;
      $id = $this->idOf($quiz, $visitor['id']);
      $refused = null;
      $ctx->storage->update('records', function ($stored) use ($quiz, $visitor, $id, $now, $passed, $score, &$mine, &$refused) {
        $list = $this->listOf($stored);
        $at = array_search($id, array_column($list, 'id'), true);
        $old = $at === false ? null : $list[$at];
        $used = $this->usedOf($old, $quiz, $now);
        if ($quiz['tries'] > 0 && $used >= $quiz['tries']) { $refused = $this->bad(409, 'You have no attempts left'); return $list; }
        if (!$old && count($list) >= self::MAX_KEPT) { $refused = $this->bad(503, "This quiz can't take any more results right now. Please try again later."); return $list; }
        // a pass that ran out is over: what comes after it starts again
        $over = $old && $this->isOver($old, $quiz, $now);
        $had = $old && $old['passed'] && !$over;
        // the first pass keeps its date, unless passes run out: then a new one starts the days again
        $passedAt = $passed ? ($had && $quiz['validDays'] === 0 ? $old['passedAt'] : $this->isoOf($now)) : ($had ? $old['passedAt'] : '');
        $item = ['id' => $id, 'quiz' => $quiz['uuid'], 'account' => $visitor['id'], 'name' => $visitor['displayName'], 'tries' => $used + 1, 'score' => $old && !$over ? max($old['score'], $score) : $score, 'passed' => $passed || $had, 'passedAt' => $passedAt, 'at' => $this->isoOf($now), 'version' => $passed || !$old ? $quiz['version'] : $old['version']];
        $mine = $this->mineOf($item, $quiz, $now);
        if ($old) { $list[$at] = $item; } else { $list[] = $item; }
        return $list;
      });
      if ($refused) { return $refused; }
    }
    return $this->fresh200(['result' => ['score' => $score, 'points' => $points, 'of' => $of, 'passed' => $passed, 'message' => $passed ? $quiz['passText'] : $quiz['failText'], 'showOwn' => $quiz['showOwn'], 'questions' => $questions] + ($mine ? ['used' => $mine['used'], 'spent' => $quiz['tries'] > 0 && $mine['used'] >= $quiz['tries'], 'until' => $mine['until']] : [])]);
  }
  /**
   * Implements operation quizResults.
   *
   * Who took a quiz and how it went, the latest first, a page at a time.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function quizResults($ctx, $req) {
    if (!$this->isEditor($ctx->user)) { return $this->bad(403, 'Only site editors can read quiz results'); }
    $quiz = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$quiz) { return $this->bad(404, 'No such quiz'); }
    $q = is_array($req['query'] ?? null) ? $req['query'] : [];
    $words = preg_split('/\s+/u', $this->cut($this->lower($this->text($q['q'] ?? null)), 200), -1, PREG_SPLIT_NO_EMPTY);
    $page = preg_match('/^[1-9]\d{0,5}$/D', $this->text($q['page'] ?? null)) ? (int) $this->text($q['page']) : 1;
    $now = $ctx->now();
    $found = $this->newest(array_values(array_filter($this->listOf($ctx->storage->read('records')), function ($s) use ($quiz, $words) {
      if ($s['quiz'] !== $quiz['uuid']) { return false; }
      $hay = $this->lower("{$s['name']} {$s['account']}");
      foreach ($words as $w) { if (!str_contains($hay, $w)) { return false; } }
      return true;
    })));
    $items = array_map(function ($s) use ($quiz, $now) { return $s + ['status' => $this->statusOf($s, $quiz, $now), 'until' => $this->untilOf($s, $quiz)]; }, array_slice($found, ($page - 1) * self::PAGE, self::PAGE));
    return $this->fresh200(['quiz' => ['uuid' => $quiz['uuid'], 'title' => $quiz['title']], 'items' => $items, 'total' => count($found), 'page' => $page, 'pageSize' => self::PAGE]);
  }
  /**
   * Implements operation quizResultsDelete.
   *
   * Deletes results for good: the ones named, or with account every result that person has. Someone whose result is deleted can start again.
   *
   * @param object $ctx
   * @param array $req
   * @return array
   */
  public function quizResultsDelete($ctx, $req) {
    if (!$this->isEditor($ctx->user)) { return $this->bad(403, 'Only site editors can read quiz results'); }
    $b = is_array($req['body'] ?? null) ? $req['body'] : [];
    $ids = array_map([$this, 'text'], is_array($b['ids'] ?? null) ? $b['ids'] : []);
    $account = $this->text($b['account'] ?? null);
    if (!$ids && $account === '') { return $this->bad(422, 'Say which results to delete'); }
    $deleted = 0;
    $ctx->storage->update('records', function ($stored) use (&$deleted, $ids, $account) {
      $list = $this->listOf($stored);
      $left = array_values(array_filter($list, function ($s) use ($ids, $account) { return !in_array($s['id'], $ids, true) && ($account === '' || $s['account'] !== $account); }));
      $deleted = count($list) - count($left);
      return $left;
    });
    return ['deleted' => $deleted];
  }

  /**
   * Implements contract views.source, operation describe.
   *
   * Offers every result as one private source, and each quiz's as one of its own.
   *
   * @param object $ctx
   * @return array
   */
  public function viewsSourceDescribe($ctx) {
    $fields = [];
    foreach ([['title', 'Name', 'text'], ['account', 'Account', 'text'], ['quiz', 'Quiz', 'text'], ['status', 'Result', 'text'], ['score', 'Score', 'number'], ['passed', 'Passed on', 'date'], ['until', 'Good until', 'date'], ['attempts', 'Attempts', 'number'], ['latest', 'Latest attempt', 'date']] as $f) { $fields[] = ['name' => $f[0], 'title' => $f[1], 'type' => $f[2]]; }
    $sources = [['id' => 'results', 'title' => 'Quiz results', 'private' => true, 'fields' => $fields]];
    foreach ($this->allQuizzes($ctx) as $q) { $sources[] = ['id' => "q-{$q['uuid']}", 'title' => 'Quiz: ' . $this->cut($q['title'], 100), 'private' => true, 'fields' => $fields]; }
    return ['title' => 'Quiz', 'sources' => $sources];
  }
  /**
   * Implements contract views.source, operation records.
   *
   * How people did, the latest first. Views shows it only to people who can edit the site.
   *
   * @param object $ctx
   * @param array $input  { source }
   * @return array
   */
  public function viewsSourceRecords($ctx, $input = []) {
    $source = $this->text($input['source'] ?? null);
    $byId = array_column($this->allQuizzes($ctx), null, 'uuid');
    $now = $ctx->now();
    $records = [];
    foreach ($this->newest($this->listOf($ctx->storage->read('records'))) as $s) {
      $q = $byId[$s['quiz']] ?? null;
      if (!$q || ($source !== 'results' && $source !== "q-{$s['quiz']}")) { continue; }
      $records[] = ['id' => $s['id'], 'title' => $s['name'], 'account' => $s['account'], 'quiz' => $q['title'], 'status' => $this->statusOf($s, $q, $now), 'score' => $s['score'], 'passed' => $s['passedAt'], 'until' => $this->untilOf($s, $q), 'attempts' => $s['tries'], 'latest' => $s['at']];
    }
    return ['records' => $records];
  }

  /**
   * Implements hook entity.before.create.
   *
   * Holds every new quiz to the same rules, whoever writes it, and keeps answers out of the public record.
   *
   * @param object $ctx
   * @return array
   */
  public function entityBeforeCreate($ctx) { return $this->guard($ctx); }
  /**
   * Implements hook entity.before.update.
   *
   * Holds a changed quiz to the same rules as a new one.
   *
   * @param object $ctx
   * @return array
   */
  public function entityBeforeUpdate($ctx) { return $this->guard($ctx); }
  /**
   * Implements hook entity.after.delete.
   *
   * Deletes the quiz's answers and results with it.
   *
   * @param object $ctx
   * @return void
   */
  public function entityAfterDelete($ctx) {
    $uuid = $ctx->subject['uuid'];
    $ctx->storage->update('keys', function ($now) use ($uuid) { $left = is_array($now) ? $now : []; unset($left[$uuid]); return $left; });
    $ctx->storage->update('records', function ($stored) use ($uuid) { return array_values(array_filter($this->listOf($stored), function ($s) use ($uuid) { return $s['quiz'] !== $uuid; })); });
  }
}
