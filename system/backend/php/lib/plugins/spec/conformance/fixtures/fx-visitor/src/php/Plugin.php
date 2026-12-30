<?php
// Who is visiting (mirrors src/nodejs/index.js)
class FxVisitorPlugin {
  private function told($ctx) { return ['visitor' => $ctx->visitor, 'user' => $ctx->user ? ((array) $ctx->user)['id'] : null, 'knows' => ((array) $ctx->site)['knowsVisitors']]; }
  public function fxVisitorMine($ctx) { return $this->told($ctx); }
  public function fxVisitorMaybe($ctx) { return ['status' => 200, 'headers' => ['Cache-Control' => 'public, max-age=300'], 'body' => $this->told($ctx)]; }
  public function fxVisitorPlain($ctx) { return $this->told($ctx); }
}
