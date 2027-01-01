<?php
// Saves many records in one call (mirrors src/nodejs/index.js)
class FxManyPlugin {
  private function note($ctx, $hook) {
    $held = count((array) (((array) $ctx->storage->read('lines'))['fxLine'] ?? []));
    $line = "$hook {$ctx->subject['title']}, $held stored";
    $ctx->storage->update('seen', function ($seen) use ($line) { return array_merge($seen ?: [], [$line]); });
  }
  private function before($ctx) {
    $this->note($ctx, 'before');
    if ($ctx->subject['title'] === 'No') { return $ctx->veto('not this one', 422); }
    return array_merge($ctx->subject, ['title' => trim($ctx->subject['title'])]);
  }
  public function entityBeforeCreate($ctx) { return $this->before($ctx); }
  public function entityBeforeUpdate($ctx) { return $this->before($ctx); }
  public function entityAfterCreate($ctx) { $this->note($ctx, 'after'); }
  public function entityAfterUpdate($ctx) { $this->note($ctx, 'after'); }
  private static function said($r) { return ['title' => $r['record']['title'] ?? null, 'veto' => $r['veto']['message'] ?? null]; }
  public function fxManySave($ctx, $req) { return ['saved' => array_map([self::class, 'said'], $ctx->entities->saveMany('fxLine', $req['body']['records']))]; }
  public function fxManyOneByOne($ctx, $req) {
    $saved = [];
    foreach ($req['body']['records'] as $r) { $saved[] = self::said($ctx->entities->save('fxLine', $r)); }
    return ['saved' => $saved];
  }
  public function fxManySeen($ctx) {
    $seen = $ctx->storage->read('seen') ?: [];
    $ctx->storage->write('seen', []);
    $titles = array_column($ctx->entities->list('fxLine'), 'title');
    sort($titles, SORT_STRING);
    return ['seen' => $seen, 'titles' => $titles];
  }
}
