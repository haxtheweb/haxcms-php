<?php
// Sends mail through a made-up service (mirrors src/nodejs/index.js)
class FxMailTransportPlugin {
  /**
   * Implements contract mail.transport, operation send.
   *
   * Hands one message to the service, with the message's id as the idempotency key.
   *
   * @param object $ctx
   * @param array $message  spec/13 section 4c.
   * @return array  [ok => true] or [error, notNow?].
   */
  public function mailTransportSend($ctx, $message) {
    $id = $message['id'];
    unset($message['id']);
    $res = $ctx->fetch('https://mail.example.org/v1/messages', [
      'method' => 'POST',
      'headers' => ['authorization' => 'Bearer ' . $ctx->settings['apiKey'], 'content-type' => 'application/json', 'idempotency-key' => $id],
      'body' => json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ]);
    if ($res['status'] < 300) { return ['ok' => true]; }
    $why = [401 => 'auth', 403 => 'auth', 429 => 'limit'];
    return ['error' => $why[$res['status']] ?? ($res['status'] < 500 ? 'refused' : 'connect')];
  }

  /**
   * Implements hook mail.before.send.
   *
   * Puts a line under the message, or vetoes it.
   *
   * @param object $ctx  subject: [plugin, subject, text, replyTo].
   * @return array  the message, or a veto.
   */
  public function mailBeforeSend($ctx) {
    if ($ctx->subject['subject'] === 'Stop') { return $ctx->veto('not this one'); }
    return ['text' => $ctx->subject['text'] . "\n\nSent by the club"] + $ctx->subject;
  }

  /**
   * Implements hook mail.after.send.
   *
   * Writes to the log what became of the message.
   *
   * @param object $ctx  subject: [plugin, subject, sent, reason].
   * @return void
   */
  public function mailAfterSend($ctx) {
    $ctx->log->info($ctx->subject['subject'] . ': ' . ($ctx->subject['sent'] ? 'sent' : $ctx->subject['reason']));
  }
}
