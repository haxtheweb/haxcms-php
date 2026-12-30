<?php
// Conformance fixture (mirrors src/nodejs/index.js): what a plugin hears when core saves a region, a template, a
// theme's settings or a system setting, and what core takes from what it returns.
class FxCoreSavesPlugin {
  private function seen($ctx, $name) {
    $s = is_array($ctx->subject) ? $ctx->subject : [];
    $settings = '';
    if (isset($s['values']) && is_array($s['values'])) {
      $keys = array_keys($s['values']);
      sort($keys, SORT_STRING);
      $settings = ' [' . implode(',', $keys) . ']';
    }
    $ctx->log->info($name . ' ' . $ctx->entityType . ' ' . (empty($s['id']) ? '-' : $s['id']) . $settings . (empty($ctx->previous) ? '' : ' was'));
    if (strpos($name, '.before.') === false) { return null; }
    $text = json_encode([$s['title'] ?? null, $s['content'] ?? null, $s['values'] ?? null]);
    if (strpos($text, 'forbidden') !== false) { return $ctx->veto('fx-core-saves: forbidden'); }
    if (strpos($text, 'please-mark') !== false) {
      if (isset($s['values'])) { return array_merge($s, ['values' => ['tagline' => 'changed by a plugin', 'jpegQuality' => 1]]); }
      return array_merge($s, ['id' => 'changed', 'title' => 'changed by a plugin', 'content' => $s['content'] . '<p>marked</p><script>alert(1)</script>']);
    }
    if (strpos($text, 'please-break') !== false) { return array_merge($s, ['content' => ['not' => 'text']]); }
    if (strpos($text, 'please-grow') !== false) { return array_merge($s, ['content' => str_repeat('x', 1048577)]); }
    return null;
  }
  public function entityBeforeCreate($ctx) { return $this->seen($ctx, 'entity.before.create'); }
  public function entityBeforeUpdate($ctx) { return $this->seen($ctx, 'entity.before.update'); }
  public function entityBeforeDelete($ctx) { return $this->seen($ctx, 'entity.before.delete'); }
  public function entityAfterCreate($ctx) { return $this->seen($ctx, 'entity.after.create'); }
  public function entityAfterUpdate($ctx) { return $this->seen($ctx, 'entity.after.update'); }
  public function entityAfterDelete($ctx) { return $this->seen($ctx, 'entity.after.delete'); }
}
