<?php
// Defines an entity other plugins may ship records of (mirrors src/nodejs/index.js)
class FxRecordsPlugin {
  private function answer($r) { return !empty($r['veto']) ? ['status' => $r['veto']['status'], 'body' => ['error' => $r['veto']['message']]] : ['status' => 200, 'body' => $r]; }
  public function fxRecordsList($ctx) { return ['cards' => $ctx->entities->list('fxCard'), 'other' => $ctx->entities->list('fxPrivateCard')]; }
  public function fxRecordsSave($ctx, $req) { return $this->answer($ctx->entities->save('fxCard', $req['body'])); }
  public function fxRecordsDelete($ctx, $req) { return $this->answer($ctx->entities->delete('fxCard', $req['body']['uuid'])); }
  // "Make a copy": the shipped record as it is now, under a new uuid
  public function fxRecordsCopy($ctx, $req) {
    $from = $ctx->entities->get('fxCard', $req['body']['uuid']);
    if (!$from) { return ['status' => 404, 'body' => ['error' => 'no such card']]; }
    return $this->answer($ctx->entities->save('fxCard', array_merge($from, ['uuid' => $req['body']['as'], 'title' => $from['title'] . ' (copy)'])));
  }
  public function fxRecordsViews($ctx) { return ['views' => $ctx->entities->views(), 'pageFields' => $ctx->entities->viewFields('page')]; }
  public function fxRecordsWho($ctx, $req) { return ['by' => $ctx->entities->shippedBy('fxCard', $req['body']['uuid'])]; }
}
