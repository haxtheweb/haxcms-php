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
    return self::screen($ctx->storage->read('entries'), $req['query'] ?? []);
  }

  /**
   * Implements schedule rotate.
   *
   * Keeps only the newest maxEntries; writes already cap the size, and this trims a backlog after the setting is lowered.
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

  private static function screen($stored, $query) {
    $log = self::normalize($stored);
    $view = self::page($log['items'], is_array($query) ? $query : []);
    $count = function ($lvl) use ($log) { return count(array_filter($log['items'], function ($e) use ($lvl) { return $e['level'] === $lvl; })); };
    $plugins = array_values(array_unique(array_map(function ($e) { return $e['plugin']; }, $log['items'])));
    sort($plugins, SORT_STRING);
    $from = ['' => 'Anything'];
    foreach ($plugins as $p) { $from[$p] = $p; }
    $values = ['level' => $view['filters']['level'] ?? '', 'plugin' => $view['filters']['plugin'] ?? '', 'q' => $view['filters']['q'] ?? ''];
    $rows = array_map(function ($e) { return ['id' => $e['id'], 'time' => $e['time'] ?? null, 'level' => $e['level'], 'plugin' => $e['plugin'], 'message' => $e['message']]; }, $view['items']);
    return [
      'title' => 'Log',
      'description' => 'Server-side warnings and errors from HAXcms and its plugins, newest first.',
      'query' => $values + ['page' => $view['page'], 'pageSize' => $view['pageSize']],
      'blocks' => [
        ['type' => 'stats', 'items' => [['label' => 'Entries', 'value' => count($log['items'])], ['label' => 'Errors', 'value' => $count('error'), 'level' => 'error'], ['label' => 'Warnings', 'value' => $count('warn'), 'level' => 'warning']]],
        [
          'type' => 'filters',
          'fields' => [
            ['property' => 'level', 'title' => 'Lowest level', 'inputMethod' => 'select', 'options' => ['' => 'Any', 'info' => 'Info', 'warn' => 'Warnings', 'error' => 'Errors']],
            ['property' => 'plugin', 'title' => 'From', 'inputMethod' => 'select', 'options' => $from],
            ['property' => 'q', 'title' => 'Message contains', 'inputMethod' => 'textfield'],
          ],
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
}
