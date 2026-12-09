<?php
// Trace probe (mirrors src/nodejs/index.js)
class FxTracePlugin {
  private function line($e) {
    $parts = [$e['kind'], $e['hook'] ?? ($e['lock'] ?? ($e['scope'] ?? null)), isset($e['lock']) ? ($e['scope'] ?? null) : null, $e['path'] ?? null, (isset($e['result']) && $e['result'] !== 'ok') ? '(' . $e['result'] . ')' : null];
    return implode(' ', array_values(array_filter($parts, function ($x) { return $x !== null && $x !== ''; })));
  }
  private function step($e) {
    $parts = [$e['kind'], $e['lock'] ?? null, $e['scope'] ?? null, (isset($e['result']) && $e['result'] !== 'ok') ? '(' . $e['result'] . ')' : null];
    return implode(' ', array_values(array_filter($parts, function ($x) { return $x !== null && $x !== ''; })));
  }
  public function fxTraceNote($ctx) { $ctx->storage->update('notes', function ($v) { return ['count' => (($v['count'] ?? 0) + 1)]; }); return ['ok' => true]; }
  public function fxTraceInfo($ctx) {
    $t = $ctx->storage->read('traces') ?: [];
    $info = $t['info'] ?? null;
    if (!is_array($info)) { return ['hasInfo' => false]; }
    $keys = array_keys($info);
    sort($keys);
    return ['hasInfo' => true, 'format' => $info['format'] ?? null, 'version' => $info['haxcms']['version'] ?? null, 'target' => $info['haxcms']['target'] ?? null, 'ownRuntime' => ($info['haxcms']['runtime'] ?? null) === (is_object($ctx->haxcms) ? ($ctx->haxcms->runtime ?? null) : ($ctx->haxcms['runtime'] ?? null)), 'caller' => $info['caller'] ?? null, 'actor' => $info['actor'] ?? null, 'keys' => $keys];
  }
  public function fxTraceLast($ctx) {
    $t = $ctx->storage->read('traces') ?: ['handed' => 0, 'hasTrace' => false, 'events' => []];
    $events = array_map(function ($e) { unset($e['ms'], $e['waitedMs']); return $e; }, $t['events'] ?? []);
    $summary = array_map([$this, 'line'], $events);
    $flow = [];
    foreach ($events as $e) { if ($e['kind'] === 'hook') { continue; } $s = $this->step($e); if (!$flow || end($flow) !== $s) { $flow[] = $s; } }
    $hooks = array_values(array_map(function ($e) { return $e['hook']; }, array_values(array_filter($events, function ($e) { return $e['kind'] === 'hook'; }))));
    // whether this plugin's settings record was written before config.after.save fired (null when either is missing)
    $rec = null; $after = null;
    foreach (array_values($events) as $i => $e) {
      if ($rec === null && $e['kind'] === 'write' && ($e['path'] ?? null) === 'plugins/fx-trace.json') { $rec = $i; }
      if ($after === null && $e['kind'] === 'hook' && ($e['hook'] ?? null) === 'config.after.save') { $after = $i; }
    }
    $recordFirst = $rec === null || $after === null ? null : $rec < $after;
    return ['handed' => $t['handed'] ?? 0, 'hasTrace' => $t['hasTrace'] ?? false, 'origin' => $t['origin'] ?? null, 'events' => array_values($events), 'summary' => $summary, 'flow' => $flow, 'hooks' => $hooks, 'recordBeforeAfterSave' => $recordFirst];
  }
  public function transactionAfterEnd($ctx) {
    $before = $ctx->storage->read('traces') ?: ['handed' => 0];
    $trace = $ctx->subject['trace'] ?? null;
    $info = isset($ctx->subject['traceInfo']) && is_array($ctx->subject['traceInfo']) ? $ctx->subject['traceInfo'] : null;
    $ctx->storage->write('traces', ['handed' => ($before['handed'] ?? 0) + 1, 'hasTrace' => is_array($trace), 'origin' => $ctx->subject['origin'] ?? null, 'events' => is_array($trace) ? $trace : [], 'info' => $info]);
    return null;
  }
}
