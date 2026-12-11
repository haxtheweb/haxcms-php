<?php
// Log (PHP). Mirrors src/nodejs/index.js and src/nodejs/log.js; output must match byte for byte.
class LogPlugin {
  const LEVELS = ['info', 'warn', 'error'];
  const RANK = ['info' => 0, 'warn' => 1, 'error' => 2];
  const FORMATS = ['json' => 'application/json', 'csv' => 'text/csv; charset=utf-8', 'ndjson' => 'application/x-ndjson', 'txt' => 'text/plain; charset=utf-8'];
  const PAGE_SIZE = 50;
  const PAGE_SIZES = [25, 50, 100, 200];
  const MESSAGE_MAX = 2000;
  const COLUMNS = ['id', 'time', 'level', 'plugin', 'scope', 'message'];
  const TRACE_FLAGS = ['veto', 'refused'];
  const TRACES_DEFAULT = 200;
  // the trace export line's format (spec/06, Format; schema/trace-callers.json)
  const TRACE_FORMAT = 1;

  /**
   * Implements contract log.sink, operation write.
   *
   * Adds each entry core hands over (its own server-side failures and every plugin's ctx.log) to the stored history, capped at maxEntries; entries below the level setting are dropped.
   *
   * @param object $ctx    Platform context (spec/13); settings.level and settings.maxEntries.
   * @param array  $entry  [time, level, plugin, scope, message].
   * @return null
   */
  public function logSinkWrite($ctx, $entry) {
    if (!self::kept($ctx->settings, $entry['level'] ?? null)) { return null; }
    $settings = $ctx->settings;
    $ctx->storage->update('entries', function ($stored) use ($entry, $settings) { return self::append($stored, $entry, $settings); });
    return null;
  }

  /**
   * Implements hook transaction.after.end.
   *
   * With the traces setting on, keeps the trace core hands over (spec/06, Traces) as one record per transaction, capped at maxTraces. Subscribed with trace: true and traceSetting: traces, so with the setting off core records nothing and this returns at once.
   *
   * @param object $ctx  Platform context (spec/13); $ctx->subject is the transaction, $ctx->subject['trace'] its events.
   * @return null
   */
  public function transactionAfterEnd($ctx) {
    $subject = is_array($ctx->subject) ? $ctx->subject : [];
    $events = $subject['trace'] ?? null;
    if (($ctx->settings['traces'] ?? null) !== true || !is_array($events)) { return null; }
    $site = is_array($ctx->site) && !empty($ctx->site['id']) ? (string) $ctx->site['id'] : null;
    $record = self::traceRecord($subject, array_values($events), $site, self::iso($ctx->now()));
    $settings = $ctx->settings;
    $ctx->storage->update('traces', function ($stored) use ($record, $settings) { return self::appendTrace($stored, $record, $settings); });
    return null;
  }

  /**
   * Implements operation logList.
   *
   * Returns one page of entries, newest first, filtered by source, lowest level and message text.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  query: [plugin, level, q, page, pageSize (default 50, at most 200)].
   * @return array  [items, total, page, pageSize].
   */
  public function logList($ctx, $req) {
    $view = self::page(self::normalize($ctx->storage->read('entries'))['items'], $req['query'] ?? []);
    return ['items' => $view['items'], 'total' => $view['total'], 'page' => $view['page'], 'pageSize' => $view['pageSize']];
  }

  /**
   * Implements operation logDelete.
   *
   * Deletes the entries named by id, the entries matching filters, or all of them, and says how many went.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  body: [ids] | [filters] | [all => true].
   * @return array  [removed, remaining, message], or 400 when nothing was named.
   */
  public function logDelete($ctx, $req) {
    $result = null;
    $body = $req['body'] ?? [];
    $ctx->storage->update('entries', function ($stored) use ($body, &$result) {
      $log = self::normalize($stored);
      $result = self::remove($log['items'], $body);
      return isset($result['error']) ? $stored : ['next' => $log['next'], 'items' => $result['keepItems']];
    });
    if (isset($result['error'])) { return ['status' => 400, 'body' => ['error' => $result['error']]]; }
    $n = $result['removed'];
    return ['removed' => $n, 'remaining' => count($result['keepItems']), 'message' => 'Deleted ' . $n . ' ' . ($n === 1 ? 'entry' : 'entries') . '.'];
  }

  /**
   * Implements operation logExport.
   *
   * Answers the entries matching the filters, newest first, as a JSON, CSV, NDJSON or text file named for today.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  query: [format (default csv), plugin, level, q].
   * @return array  [status, headers, body].
   */
  public function logExport($ctx, $req) {
    $q = $req['query'] ?? [];
    $format = isset($q['format']) && $q['format'] !== '' ? (string) $q['format'] : 'csv';
    $file = self::render(self::matching(self::normalize($ctx->storage->read('entries'))['items'], self::filtersFrom($q)), $format);
    if ($file === null) { return ['status' => 400, 'body' => ['error' => 'unknown format "' . $format . '"; use json, csv, ndjson or txt']]; }
    return ['status' => 200, 'headers' => ['content-type' => $file['type'], 'content-disposition' => 'attachment; filename="haxcms-log-' . self::day($ctx->now()) . '.' . $file['ext'] . '"'], 'body' => $file['body']];
  }

  /**
   * Implements operation logScreen.
   *
   * Builds the log's screen in the workbench for one query: counts, filters, export and delete actions, and a page of entries.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  query: [plugin, level, q, page, pageSize].
   * @return array  A screen document (schema/admin-screen.schema.json).
   */
  public function logScreen($ctx, $req) {
    return self::screen($ctx->storage->read('entries'), $req['query'] ?? [], $ctx->storage->read('traces'), ($ctx->settings['traces'] ?? null) === true);
  }

  /**
   * Implements operation logTraceList.
   *
   * Returns one page of kept traces, newest first, filtered by operation and by whether a veto or a refused write happened.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  query: [op, flag (veto | refused), page, pageSize (default 50, at most 200)].
   * @return array  [items, total, page, pageSize].
   */
  public function logTraceList($ctx, $req) {
    $view = self::tracePage(self::normalize($ctx->storage->read('traces'))['items'], $req['query'] ?? []);
    return ['items' => $view['items'], 'total' => $view['total'], 'page' => $view['page'], 'pageSize' => $view['pageSize']];
  }

  /**
   * Implements operation logTraceDelete.
   *
   * Deletes the traces named by id, the traces matching filters, or all of them, and says how many went.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  body: [ids] | [filters] | [all => true].
   * @return array  [removed, remaining, message], or 400 when nothing was named.
   */
  public function logTraceDelete($ctx, $req) {
    $result = null;
    $body = $req['body'] ?? [];
    $ctx->storage->update('traces', function ($stored) use ($body, &$result) {
      $t = self::normalize($stored);
      $result = self::removeTraces($t['items'], $body);
      return isset($result['error']) ? $stored : ['next' => $t['next'], 'items' => $result['keepItems']];
    });
    if (isset($result['error'])) { return ['status' => 400, 'body' => ['error' => $result['error']]]; }
    $n = $result['removed'];
    return ['removed' => $n, 'remaining' => count($result['keepItems']), 'message' => 'Deleted ' . $n . ' ' . ($n === 1 ? 'trace' : 'traces') . '.'];
  }

  /**
   * Implements operation logTraceExport.
   *
   * Answers the traces matching the filters, newest first, as newline-delimited JSON in the spec/06 trace format, one transaction per line, in a file named for today.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  query: [format (ndjson, the default and only one), op, flag].
   * @return array  [status, headers, body].
   */
  public function logTraceExport($ctx, $req) {
    $q = $req['query'] ?? [];
    $format = isset($q['format']) && $q['format'] !== '' ? (string) $q['format'] : 'ndjson';
    if ($format !== 'ndjson') { return ['status' => 400, 'body' => ['error' => 'unknown format "' . $format . '"; traces export as ndjson']]; }
    $body = self::renderTraces(self::matchingTraces(self::normalize($ctx->storage->read('traces'))['items'], self::traceFiltersFrom($q)));
    return ['status' => 200, 'headers' => ['content-type' => 'application/x-ndjson', 'content-disposition' => 'attachment; filename="haxcms-traces-' . self::day($ctx->now()) . '.ndjson"'], 'body' => $body];
  }

  /**
   * Implements schedule rotate.
   *
   * Keeps only the newest maxEntries entries and maxTraces traces; writes already cap the size, and this trims a backlog after a setting is lowered.
   *
   * @param object $ctx  Platform context (spec/13).
   * @return null
   */
  public function rotate($ctx) {
    $settings = $ctx->settings;
    $ctx->storage->update('entries', function ($stored) use ($settings) {
      $log = self::normalize($stored);
      return ['next' => $log['next'], 'items' => array_slice($log['items'], -self::keep($settings))];
    });
    // traces kept from when trace mode was on, after maxTraces is lowered; nothing to do when none were ever kept
    if ($ctx->storage->read('traces') === null) { return null; }
    $ctx->storage->update('traces', function ($stored) use ($settings) {
      $t = self::normalize($stored);
      return ['next' => $t['next'], 'items' => array_slice($t['items'], -self::keepTraces($settings))];
    });
    return null;
  }

  // ---- logic, mirroring src/nodejs/log.js ----

  private static function normalize($stored) {
    $stored = is_array($stored) ? $stored : [];
    $items = isset($stored['items']) && is_array($stored['items']) ? array_values($stored['items']) : [];
    $last = $items ? (int) ($items[count($items) - 1]['id'] ?? 0) : 0;
    $next = isset($stored['next']) && is_int($stored['next']) && $stored['next'] > $last ? $stored['next'] : $last + 1;
    return ['next' => $next, 'items' => $items];
  }

  private static function intOr($v, $fallback) {
    if (is_int($v)) { return $v; }
    if (is_float($v) && is_finite($v)) { return (int) floor($v); }
    if (is_string($v) && is_numeric($v)) { return (int) floor((float) $v); }
    return $fallback;
  }

  private static function keep($settings) {
    $n = self::intOr($settings['maxEntries'] ?? null, 0);
    return max(1, $n !== 0 ? $n : 2000);
  }

  private static function kept($settings, $level) {
    $min = self::RANK[$settings['level'] ?? ''] ?? self::RANK['warn'];
    return (self::RANK[$level] ?? 0) >= $min;
  }

  private static function append($stored, $entry, $settings) {
    $log = self::normalize($stored);
    $level = in_array($entry['level'] ?? null, self::LEVELS, true) ? $entry['level'] : 'info';
    $log['items'][] = [
      'id' => $log['next'],
      'time' => $entry['time'] ?? null,
      'level' => $level,
      'plugin' => !empty($entry['plugin']) ? (string) $entry['plugin'] : 'core',
      'scope' => !empty($entry['scope']) ? (string) $entry['scope'] : 'system',
      'message' => mb_substr((string) ($entry['message'] ?? ''), 0, self::MESSAGE_MAX),
    ];
    return ['next' => $log['next'] + 1, 'items' => array_slice($log['items'], -self::keep($settings))];
  }

  private static function filtersFrom($src) {
    $f = [];
    if (isset($src['plugin']) && is_string($src['plugin']) && $src['plugin'] !== '') { $f['plugin'] = $src['plugin']; }
    if (isset($src['level']) && in_array($src['level'], self::LEVELS, true)) { $f['level'] = $src['level']; }
    if (isset($src['q']) && is_string($src['q']) && trim($src['q']) !== '') { $f['q'] = mb_substr(trim($src['q']), 0, 200); }
    return $f;
  }

  private static function matching($items, $f) {
    $q = isset($f['q']) ? mb_strtolower($f['q']) : null;
    $out = array_values(array_filter($items, function ($e) use ($f, $q) {
      return (!isset($f['plugin']) || $e['plugin'] === $f['plugin'])
        && (!isset($f['level']) || (self::RANK[$e['level']] ?? 0) >= self::RANK[$f['level']])
        && ($q === null || mb_strpos(mb_strtolower((string) $e['message']), $q) !== false);
    }));
    return array_reverse($out);
  }

  private static function page($items, $query) {
    $f = self::filtersFrom($query);
    $all = self::matching($items, $f);
    $size = self::intOr($query['pageSize'] ?? null, 0);
    $pageSize = min(200, max(1, $size !== 0 ? $size : self::PAGE_SIZE));
    $pages = max(1, (int) ceil(count($all) / $pageSize));
    $req = self::intOr($query['page'] ?? null, 0);
    $p = min($pages, max(1, $req !== 0 ? $req : 1));
    return ['filters' => $f, 'items' => array_slice($all, ($p - 1) * $pageSize, $pageSize), 'total' => count($all), 'page' => $p, 'pageSize' => $pageSize];
  }

  private static function remove($items, $body) {
    $b = is_array($body) ? $body : [];
    if (($b['all'] ?? null) === true) { return ['keepItems' => [], 'removed' => count($items)]; }
    if (isset($b['ids']) && is_array($b['ids']) && count($b['ids'])) {
      $ids = array_map(function ($x) { return (float) $x; }, $b['ids']);
      $keepItems = array_values(array_filter($items, function ($e) use ($ids) { return !in_array((float) $e['id'], $ids, true); }));
      return ['keepItems' => $keepItems, 'removed' => count($items) - count($keepItems)];
    }
    if (isset($b['filters']) && is_array($b['filters'])) {
      $f = self::filtersFrom($b['filters']);
      if (!$f) { return ['error' => 'filters named nothing to match; send all: true to delete everything']; }
      $gone = array_map(function ($e) { return $e['id']; }, self::matching($items, $f));
      $keepItems = array_values(array_filter($items, function ($e) use ($gone) { return !in_array($e['id'], $gone, true); }));
      return ['keepItems' => $keepItems, 'removed' => count($items) - count($keepItems)];
    }
    return ['error' => 'name the entries to delete: ids, filters, or all: true'];
  }

  private static function csvCell($v) {
    $s = $v === null ? '' : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
    if (preg_match('/^[=+\-@\t\r]/', $s)) { $s = "'" . $s; }
    return '"' . str_replace('"', '""', $s) . '"';
  }

  private static function json($v, $pretty) {
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
    if (!$pretty) { return json_encode($v, $flags); }
    // PHP indents by four spaces, Node's JSON.stringify(v, null, 2) by two; line starts are always structural
    return preg_replace_callback('/^( +)/m', function ($m) { return str_repeat(' ', intdiv(strlen($m[1]), 2)); }, json_encode($v, $flags | JSON_PRETTY_PRINT));
  }

  private static function render($entries, $format) {
    if (!isset(self::FORMATS[$format])) { return null; }
    if ($format === 'json') { $body = self::json(array_values($entries), true) . "\n"; }
    elseif ($format === 'ndjson') { $body = implode('', array_map(function ($e) { return self::json($e, false) . "\n"; }, $entries)); }
    elseif ($format === 'csv') {
      $rows = [self::COLUMNS];
      foreach ($entries as $e) { $rows[] = array_map(function ($c) use ($e) { return $e[$c] ?? null; }, self::COLUMNS); }
      $body = implode('', array_map(function ($row) { return implode(',', array_map([self::class, 'csvCell'], $row)) . "\r\n"; }, $rows));
    } else {
      $body = implode('', array_map(function ($e) {
        return ($e['time'] ?? '-') . ' [' . $e['level'] . '] ' . $e['plugin'] . ' (' . $e['scope'] . '): ' . preg_replace('/\r?\n/', ' ', (string) $e['message']) . "\n";
      }, $entries));
    }
    return ['body' => $body, 'type' => self::FORMATS[$format], 'ext' => $format];
  }

  private static function day($ms) {
    return gmdate('Y-m-d', intdiv((int) $ms, 1000));
  }

  const VIEW_FIELD = ['property' => 'view', 'title' => 'Show', 'inputMethod' => 'select', 'options' => ['entries' => 'Entries', 'traces' => 'Traces']];

  private static function screen($stored, $query, $traces = null, $tracesOn = false) {
    $q = is_array($query) ? $query : [];
    $kept = self::normalize($traces)['items'];
    $switchable = $tracesOn === true || count($kept) > 0;
    if ($switchable && ($q['view'] ?? null) === 'traces') { return self::tracesScreen($kept, $q, $tracesOn === true); }
    return self::entriesScreen($stored, $q, $switchable);
  }

  private static function entriesScreen($stored, $query, $switchable) {
    $log = self::normalize($stored);
    $view = self::page($log['items'], is_array($query) ? $query : []);
    $count = function ($lvl) use ($log) { return count(array_filter($log['items'], function ($e) use ($lvl) { return $e['level'] === $lvl; })); };
    $plugins = array_values(array_unique(array_map(function ($e) { return $e['plugin']; }, $log['items'])));
    sort($plugins, SORT_STRING);
    $from = ['' => 'Anything'];
    foreach ($plugins as $p) { $from[$p] = $p; }
    $values = ($switchable ? ['view' => 'entries'] : []) + ['level' => $view['filters']['level'] ?? '', 'plugin' => $view['filters']['plugin'] ?? '', 'q' => $view['filters']['q'] ?? ''];
    $rows = array_map(function ($e) { return ['id' => $e['id'], 'time' => $e['time'] ?? null, 'level' => $e['level'], 'plugin' => $e['plugin'], 'message' => $e['message']]; }, $view['items']);
    return [
      'title' => 'Log',
      'description' => 'Server-side warnings and errors from HAXcms and its plugins, newest first.',
      'query' => $values + ['page' => $view['page'], 'pageSize' => $view['pageSize']],
      'blocks' => [
        ['type' => 'stats', 'items' => [['label' => 'Entries', 'value' => count($log['items'])], ['label' => 'Errors', 'value' => $count('error'), 'level' => 'error'], ['label' => 'Warnings', 'value' => $count('warn'), 'level' => 'warning']]],
        [
          'type' => 'filters',
          'fields' => array_merge($switchable ? [self::VIEW_FIELD] : [], [
            ['property' => 'level', 'title' => 'Lowest level', 'inputMethod' => 'select', 'options' => ['' => 'Any', 'info' => 'Info', 'warn' => 'Warnings', 'error' => 'Errors']],
            ['property' => 'plugin', 'title' => 'From', 'inputMethod' => 'select', 'options' => $from],
            ['property' => 'q', 'title' => 'Message contains', 'inputMethod' => 'textfield'],
          ]),
          'values' => $values,
        ],
        [
          'type' => 'actions',
          'items' => [
            ['id' => 'export', 'label' => 'Export', 'icon' => 'icons:file-download', 'operation' => 'logExport', 'filters' => true, 'download' => ['param' => 'format', 'formats' => [['value' => 'csv', 'label' => 'CSV'], ['value' => 'json', 'label' => 'JSON'], ['value' => 'ndjson', 'label' => 'NDJSON'], ['value' => 'txt', 'label' => 'Text']]]],
            ['id' => 'delete-selected', 'label' => 'Delete selected', 'icon' => 'icons:delete', 'variant' => 'danger', 'operation' => 'logDelete', 'selection' => 'required', 'confirm' => 'Delete the selected entries? This cannot be undone.'],
            ['id' => 'delete-matching', 'label' => 'Delete matching', 'icon' => 'icons:delete-sweep', 'variant' => 'danger', 'operation' => 'logDelete', 'filters' => true, 'confirm' => 'Delete every entry matching the filters? This cannot be undone.'],
            ['id' => 'delete-all', 'label' => 'Delete all', 'icon' => 'icons:delete-forever', 'variant' => 'danger', 'operation' => 'logDelete', 'body' => ['all' => true], 'confirm' => 'Delete the whole log? This cannot be undone.'],
          ],
        ],
        [
          'type' => 'table',
          'caption' => 'Log entries',
          'columns' => [['key' => 'time', 'label' => 'Time', 'kind' => 'time'], ['key' => 'level', 'label' => 'Level', 'kind' => 'level'], ['key' => 'plugin', 'label' => 'From'], ['key' => 'message', 'label' => 'Message', 'kind' => 'code']],
          'rows' => array_values($rows),
          'rowKey' => 'id',
          'select' => true,
          'empty' => $view['filters'] ? 'No entries match these filters.' : 'Nothing has been logged.',
          'paging' => ['page' => $view['page'], 'pageSize' => $view['pageSize'], 'total' => $view['total'], 'pageSizes' => self::PAGE_SIZES],
        ],
      ],
    ];
  }
  // ---- trace mode, mirroring the trace functions in src/nodejs/log.js ----

  private static function iso($ms) {
    $ms = (int) $ms;
    return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000);
  }

  private static function keepTraces($settings) {
    $n = self::intOr($settings['maxTraces'] ?? null, 0);
    return max(1, $n !== 0 ? $n : self::TRACES_DEFAULT);
  }

  // where a trace came from (spec/06, Traces), from the traceInfo core hands a trace subscriber: only the known
  // fields, as plain strings; mirrors traceSource in src/nodejs/log.js
  private static function traceSource($info) {
    $i = is_array($info) ? $info : [];
    $h = isset($i['haxcms']) && is_array($i['haxcms']) ? $i['haxcms'] : null;
    $c = isset($i['caller']) && is_array($i['caller']) ? $i['caller'] : null;
    $str = function ($v) { return is_string($v) && $v !== '' ? $v : null; };
    $caller = null;
    if ($c !== null && $str($c['name'] ?? null) !== null) {
      $caller = ['name' => $str($c['name'])];
      if ($str($c['version'] ?? null) !== null) { $caller['version'] = $str($c['version']); }
      $caller['declared'] = true;
    }
    return [
      'haxcms' => $h !== null ? ['version' => $str($h['version'] ?? null), 'runtime' => $str($h['runtime'] ?? null), 'target' => $str($h['target'] ?? null)] : null,
      'caller' => $caller,
      'actor' => (($i['actor'] ?? null) === 'agent' || ($i['actor'] ?? null) === 'human') ? $i['actor'] : null,
    ];
  }

  // one line for the screen: the backend, its version and target, the declared client and who drove it; mirrors generatedBy
  private static function generatedBy($t) {
    $h = $t['haxcms'] ?? null;
    $c = $t['caller'] ?? null;
    $backend = '';
    if (is_array($h)) {
      $backend = implode(' ', array_values(array_filter([$h['runtime'] ?? null, $h['version'] ?? null], function ($x) { return $x !== null && $x !== ''; })));
      if (($h['target'] ?? null) !== null && $h['target'] !== '') { $backend .= ' (' . $h['target'] . ')'; }
    }
    $via = '';
    if (is_array($c)) {
      $via = 'via ' . (($c['name'] ?? '') === 'unknown' ? 'an unknown client' : implode(' ', array_values(array_filter([$c['name'] ?? null, $c['version'] ?? null], function ($x) { return $x !== null && $x !== ''; }))));
    }
    $actor = $t['actor'] ?? null;
    $by = $actor === 'agent' ? 'by an agent' : ($actor === 'human' ? 'by a person' : '');
    return implode(', ', array_values(array_filter([$backend, $via, $by], function ($x) { return $x !== ''; })));
  }

  private static function traceRecord($subject, $events, $site, $time) {
    $request = null;
    $response = null;
    $duration = 0;
    $veto = false;
    $refused = false;
    foreach ($events as $e) {
      if (!is_array($e)) { continue; }
      if ($request === null && ($e['kind'] ?? null) === 'request') { $request = $e; }
      if (($e['kind'] ?? null) === 'response') { $response = $e; }
      if (isset($e['ms']) && (is_int($e['ms']) || is_float($e['ms'])) && $e['ms'] > $duration) { $duration = $e['ms']; }
      if (($e['result'] ?? null) === 'veto') { $veto = true; }
      if (($e['result'] ?? null) === 'refused') { $refused = true; }
    }
    $op = ($request['op'] ?? null) ?: (($response['op'] ?? null) ?: null);
    return [
      'time' => $time,
      'trace' => isset($subject['id']) ? (string) $subject['id'] : null,
      'origin' => isset($subject['origin']) ? (string) $subject['origin'] : null,
      'op' => $op === null ? null : (string) $op,
      'site' => $site,
    ] + self::traceSource($subject['traceInfo'] ?? null) + [
      'status' => $response !== null && is_int($response['status'] ?? null) ? $response['status'] : null,
      'durationMs' => $duration,
      'veto' => $veto,
      'refused' => $refused,
      'events' => $events,
    ];
  }

  private static function appendTrace($stored, $record, $settings) {
    $t = self::normalize($stored);
    $t['items'][] = ['id' => $t['next']] + $record;
    return ['next' => $t['next'] + 1, 'items' => array_slice($t['items'], -self::keepTraces($settings))];
  }

  private static function traceFiltersFrom($src) {
    $f = [];
    if (isset($src['op']) && is_string($src['op']) && $src['op'] !== '') { $f['op'] = $src['op']; }
    if (isset($src['flag']) && in_array($src['flag'], self::TRACE_FLAGS, true)) { $f['flag'] = $src['flag']; }
    return $f;
  }

  private static function matchingTraces($items, $f) {
    $out = array_values(array_filter($items, function ($t) use ($f) {
      return (!isset($f['op']) || ($t['op'] ?? null) === $f['op']) && (!isset($f['flag']) || ($t[$f['flag']] ?? null) === true);
    }));
    return array_reverse($out);
  }

  private static function tracePage($items, $query) {
    $f = self::traceFiltersFrom($query);
    $all = self::matchingTraces($items, $f);
    $size = self::intOr($query['pageSize'] ?? null, 0);
    $pageSize = min(200, max(1, $size !== 0 ? $size : self::PAGE_SIZE));
    $pages = max(1, (int) ceil(count($all) / $pageSize));
    $req = self::intOr($query['page'] ?? null, 0);
    $p = min($pages, max(1, $req !== 0 ? $req : 1));
    return ['filters' => $f, 'items' => array_slice($all, ($p - 1) * $pageSize, $pageSize), 'total' => count($all), 'page' => $p, 'pageSize' => $pageSize];
  }

  private static function removeTraces($items, $body) {
    $b = is_array($body) ? $body : [];
    if (($b['all'] ?? null) === true) { return ['keepItems' => [], 'removed' => count($items)]; }
    if (isset($b['ids']) && is_array($b['ids']) && count($b['ids'])) {
      $ids = array_map(function ($x) { return (float) $x; }, $b['ids']);
      $keepItems = array_values(array_filter($items, function ($t) use ($ids) { return !in_array((float) $t['id'], $ids, true); }));
      return ['keepItems' => $keepItems, 'removed' => count($items) - count($keepItems)];
    }
    if (isset($b['filters']) && is_array($b['filters'])) {
      $f = self::traceFiltersFrom($b['filters']);
      if (!$f) { return ['error' => 'filters named nothing to match; send all: true to delete everything']; }
      $gone = array_map(function ($t) { return $t['id']; }, self::matchingTraces($items, $f));
      $keepItems = array_values(array_filter($items, function ($t) use ($gone) { return !in_array($t['id'], $gone, true); }));
      return ['keepItems' => $keepItems, 'removed' => count($items) - count($keepItems)];
    }
    return ['error' => 'name the traces to delete: ids, filters, or all: true'];
  }

  // one kept trace as a spec/06 export line (Format); haxcms and caller only when they were recorded; mirrors traceLine
  private static function traceLine($t) {
    $line = ['format' => self::TRACE_FORMAT, 'trace' => $t['trace'] ?? null, 'origin' => $t['origin'] ?? null, 'site' => $t['site'] ?? null];
    if (!empty($t['haxcms'])) { $line['haxcms'] = $t['haxcms']; }
    if (!empty($t['caller'])) { $line['caller'] = $t['caller']; }
    if (!empty($t['actor'])) { $line['actor'] = $t['actor']; }
    $line['events'] = isset($t['events']) && is_array($t['events']) ? array_values($t['events']) : [];
    return $line;
  }

  private static function renderTraces($items) {
    // one transaction per line (spec/06, Format)
    return implode('', array_map(function ($t) { return self::json(self::traceLine($t), false) . "\n"; }, $items));
  }

  // a kept trace by its record id (the table's rowKey), from a query value; null when it is not kept
  private static function keptTrace($items, $value) {
    if (!is_scalar($value) || !preg_match('/^[1-9][0-9]*$/D', (string) $value)) { return null; }
    $id = (int) $value;
    foreach ($items as $t) { if (($t['id'] ?? null) === $id) { return $t; } }
    return null;
  }

  // how a kept trace is named in the Replay and Compare with pickers; mirrors traceOption
  private static function traceOption($t) {
    $parts = ['#' . $t['id'], (string) (($t['op'] ?? '') ?: ($t['origin'] ?? '')), isset($t['status']) ? (string) $t['status'] : ''];
    return implode(' · ', array_values(array_filter($parts, function ($x) { return $x !== ''; })));
  }

  private static function tracesScreen($items, $query, $tracesOn) {
    $view = self::tracePage($items, $query);
    $ops = [];
    foreach ($items as $t) { if (isset($t['op']) && is_string($t['op']) && $t['op'] !== '') { $ops[$t['op']] = true; } }
    $ops = array_keys($ops);
    sort($ops, SORT_STRING);
    $opOptions = ['' => 'Any'];
    foreach ($ops as $o) { $opOptions[$o] = $o; }
    // Replay (spec/07 7.1a, trace block): the row's Replay button sets replay; Compare with picks a second trace
    $replay = self::keptTrace($items, $query['replay'] ?? null);
    $compare = $replay !== null ? self::keptTrace($items, $query['compare'] ?? null) : null;
    $both = $compare !== null && $compare['id'] !== $replay['id'] ? $compare : null;
    $asked = isset($query['replay']) && $query['replay'] !== '';
    $values = ['view' => 'traces', 'op' => $view['filters']['op'] ?? '', 'flag' => $view['filters']['flag'] ?? '', 'replay' => $replay !== null ? (string) $replay['id'] : ''];
    if ($replay !== null) { $values['compare'] = $both !== null ? (string) $both['id'] : ''; }
    $pick = function ($none, $skip = null) use ($items) {
      $o = ['' => $none];
      foreach (array_reverse($items) as $t) { if ($skip === null || $t['id'] !== $skip['id']) { $o[(string) $t['id']] = self::traceOption($t); } }
      return $o;
    };
    $count = function ($k) use ($items) { return count(array_filter($items, function ($t) use ($k) { return ($t[$k] ?? null) === true; })); };
    $rows = array_map(function ($t) {
      $happened = implode(', ', array_values(array_filter(self::TRACE_FLAGS, function ($k) use ($t) { return ($t[$k] ?? null) === true; })));
      return ['id' => $t['id'], 'time' => $t['time'] ?? null, 'origin' => $t['origin'] ?? null, 'op' => $t['op'] ?? null, 'generatedBy' => self::generatedBy($t), 'status' => $t['status'] ?? null, 'events' => isset($t['events']) && is_array($t['events']) ? count($t['events']) : 0, 'durationMs' => $t['durationMs'] ?? 0, 'happened' => $happened];
    }, $view['items']);
    $blocks = [];
    if (!$tracesOn) { $blocks[] = ['type' => 'notice', 'level' => 'info', 'text' => 'Trace recording is off. These are the traces kept from when it was on; turn on Record traces in the settings to record more.']; }
    if ($asked && $replay === null) { $blocks[] = ['type' => 'notice', 'level' => 'warning', 'text' => 'That trace is no longer kept.']; }
    $blocks[] = ['type' => 'stats', 'items' => [['label' => 'Traces', 'value' => count($items)], ['label' => 'Vetoed', 'value' => $count('veto'), 'level' => 'warning'], ['label' => 'Refused writes', 'value' => $count('refused'), 'level' => 'error']]];
    $blocks[] = [
      'type' => 'filters',
      'fields' => [
        self::VIEW_FIELD,
        ['property' => 'op', 'title' => 'Operation', 'inputMethod' => 'select', 'options' => $opOptions],
        ['property' => 'flag', 'title' => 'Happened', 'inputMethod' => 'select', 'options' => ['' => 'Anything', 'veto' => 'A veto', 'refused' => 'A refused write']],
        ['property' => 'replay', 'title' => 'Replay', 'inputMethod' => 'select', 'options' => $pick('None')],
      ],
      'values' => $values,
    ];
    if ($replay !== null) { $blocks[count($blocks) - 1]['fields'][] = ['property' => 'compare', 'title' => 'Compare with', 'inputMethod' => 'select', 'options' => $pick('Nothing', $replay)]; }
    $blocks[] = [
      'type' => 'actions',
      'items' => [
        ['id' => 'export-traces', 'label' => 'Export', 'icon' => 'icons:file-download', 'operation' => 'logTraceExport', 'filters' => true, 'download' => ['param' => 'format', 'formats' => [['value' => 'ndjson', 'label' => 'NDJSON']]]],
        ['id' => 'delete-selected-traces', 'label' => 'Delete selected', 'icon' => 'icons:delete', 'variant' => 'danger', 'operation' => 'logTraceDelete', 'selection' => 'required', 'confirm' => 'Delete the selected traces? This cannot be undone.'],
        ['id' => 'delete-matching-traces', 'label' => 'Delete matching', 'icon' => 'icons:delete-sweep', 'variant' => 'danger', 'operation' => 'logTraceDelete', 'filters' => true, 'confirm' => 'Delete every trace matching the filters? This cannot be undone.'],
        ['id' => 'delete-all-traces', 'label' => 'Delete all', 'icon' => 'icons:delete-forever', 'variant' => 'danger', 'operation' => 'logTraceDelete', 'body' => ['all' => true], 'confirm' => 'Delete every trace? This cannot be undone.'],
      ],
    ];
    if ($replay !== null) {
      $block = ['type' => 'trace', 'caption' => 'Trace ' . self::traceOption($replay) . ($both !== null ? ', compared with ' . self::traceOption($both) : ''), 'trace' => self::traceLine($replay)];
      if ($both !== null) { $block['compare'] = self::traceLine($both); }
      $blocks[] = $block;
    }
    $blocks[] = [
      'type' => 'table',
      'caption' => 'Traces',
      'columns' => [
        ['key' => 'time', 'label' => 'Time', 'kind' => 'time'],
        ['key' => 'origin', 'label' => 'Origin', 'kind' => 'code'],
        ['key' => 'op', 'label' => 'Operation', 'kind' => 'code'],
        ['key' => 'generatedBy', 'label' => 'Generated by'],
        ['key' => 'status', 'label' => 'Status', 'kind' => 'number'],
        ['key' => 'events', 'label' => 'Events', 'kind' => 'number'],
        ['key' => 'durationMs', 'label' => 'Duration (ms)', 'kind' => 'number'],
        ['key' => 'happened', 'label' => 'Happened'],
      ],
      'rows' => array_values($rows),
      'rowKey' => 'id',
      'select' => true,
      'rowAction' => ['label' => 'Replay', 'icon' => 'av:play-arrow', 'param' => 'replay'],
      'empty' => $view['filters'] ? 'No traces match these filters.' : ($tracesOn ? 'No traces yet: each request that runs a transaction adds one.' : 'No traces are kept.'),
      'paging' => ['page' => $view['page'], 'pageSize' => $view['pageSize'], 'total' => $view['total'], 'pageSizes' => self::PAGE_SIZES],
    ];
    return [
      'title' => 'Log',
      'description' => 'One trace per transaction, newest first: every hook, the storage scope, the site lock and each file read or written.',
      'query' => $values + ['page' => $view['page'], 'pageSize' => $view['pageSize']],
      'blocks' => $blocks,
    ];
  }
}
