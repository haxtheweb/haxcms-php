<?php
// Subscribes without asking for a trace (mirrors src/nodejs/index.js)
class FxTracePlainPlugin {
  public function fxTracePlainLast($ctx) { return $ctx->storage->read('traces') ?: ['handed' => 0, 'hasTrace' => false]; }
  public function transactionAfterEnd($ctx) {
    $before = $ctx->storage->read('traces') ?: ['handed' => 0];
    $ctx->storage->write('traces', ['handed' => ($before['handed'] ?? 0) + 1, 'hasTrace' => is_array($ctx->subject) && array_key_exists('trace', $ctx->subject)]);
    return null;
  }
}
