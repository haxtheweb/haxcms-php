<?php
// Admin panel probe (mirrors src/nodejs/index.js)
class FxAdminPlugin {
  public function fxAdminScreen($ctx) {
    $greeting = isset($ctx->settings['greeting']) && $ctx->settings['greeting'] !== '' ? $ctx->settings['greeting'] : 'hello';
    return ['title' => 'Admin probe', 'query' => ['page' => 1], 'blocks' => [['type' => 'notice', 'level' => 'info', 'text' => $greeting]]];
  }
}
