<?php
// Spam guard (PHP). Mirrors src/nodejs/index.js. Subscribes to comments.before.create, which the comments plugin
// defines and fires.
class SpamGuardPlugin {
  /**
   * Implements hook comments.before.create.
   *
   * Refuses comments with more links than the maxLinks setting allows and holds comments that contain a blocked word
   * as pending for review. The comments plugin defines and fires this hook.
   *
   * @param object $ctx  subject: the draft comment (pageId, authorId, authorName, body, status).
   * @return array  the comment (status pending when held), or a veto.
   */
  public function commentsBeforeCreate($ctx) {
    $c = $ctx->subject;
    $body = (string) ($c['body'] ?? '');
    $max = (int) ($ctx->settings['maxLinks'] ?? 0);
    $links = preg_match_all('/https?:\/\/|www\./i', $body);
    if ($links > $max) { return $ctx->veto($max === 0 ? "Comments can't have links." : "Comments can have at most $max " . ($max === 1 ? 'link' : 'links') . '.', 422); }
    $lower = mb_strtolower($body, 'UTF-8');
    foreach (explode("\n", (string) ($ctx->settings['blockedWords'] ?? '')) as $w) {
      $w = mb_strtolower(trim($w), 'UTF-8');
      if ($w !== '' && strpos($lower, $w) !== false) {
        $ctx->log->info("held a comment on {$c['pageId']} for review (blocked word)");
        $c['status'] = 'pending';
        return $c;
      }
    }
    return $c;
  }
}
