<?php
// Mail probe (mirrors src/nodejs/index.js)
class FxMailPlugin {
  private function send($ctx, $message) {
    try { return $ctx->mail->send($message); } catch (\Throwable $e) { return ['error' => $e->getMessage()]; }
  }
  public function fxMailSend($ctx, $req) { return $this->send($ctx, $req['body']['message'] ?? null); }
  public function fxMailAtomic($ctx, $req) {
    $sent = $this->send($ctx, $req['body']['message'] ?? null);
    if (!empty($req['body']['fail'])) { throw new Exception('fx-mail failed after sending'); }
    return $sent;
  }
  public function fxMailText($ctx, $req) {
    try {
      $text = $ctx->mail->text($req['body']['name'], $req['body']['values'] ?? []);
      return ['text' => $text] + $ctx->mail->send(['to' => ['setting' => 'notify'], 'subject' => 'Hi', 'text' => $text]);
    } catch (\Throwable $e) { return ['error' => $e->getMessage()]; }
  }
  public function fxMailAround($ctx, $req) { return $ctx->contracts->call('mail.transport', 'send', $req['body']['message'], ['plugin' => 'fx-mail-transport']); }
  public function fxMailLink($ctx, $req) {
    return ['available' => $ctx->mail->available(), 'home' => $ctx->mail->link(), 'page' => $ctx->mail->link($req['body']['path'])];
  }
}
