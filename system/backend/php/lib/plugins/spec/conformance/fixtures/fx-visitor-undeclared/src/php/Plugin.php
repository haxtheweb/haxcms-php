<?php
// Asks who is visiting without visitors:identity (mirrors src/nodejs/index.js)
class FxVisitorUndeclaredPlugin {
  public function fxVisitorUndeclaredMine($ctx) { return ['visitor' => $ctx->visitor]; }
  public function fxVisitorUndeclaredMaybe($ctx) { return ['visitor' => $ctx->visitor]; }
}
