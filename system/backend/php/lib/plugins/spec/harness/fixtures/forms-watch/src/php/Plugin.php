<?php
// Refuses submissions with links, and keeps word of the ones that were kept.
class FormsWatchPlugin {
  // hook: forms.before.submit
  public function formsBeforeSubmit($ctx) {
    foreach ($ctx->subject['answers'] as $a) { if (str_contains((string) $a['value'], 'http')) { return $ctx->veto('No links, please', 422); } }
    return null;
  }
  // hook: forms.after.submit
  public function formsAfterSubmit($ctx) {
    $ctx->entities->save('formsHeard', ['id' => $ctx->subject['id'], 'said' => array_map(function ($a) { return "{$a['label']}: {$a['value']}"; }, $ctx->subject['answers'])]);
  }
}
