<?php
// Mirrors src/nodejs/index.js: reads its upload with ctx->upload->text.
class FxUploadPlugin {
  public function importPlatformConvert($ctx, $input) {
    try {
      $text = $ctx->upload->text($input['files'][0] ?? null, !empty($input['maxBytes']) ? ['maxBytes' => $input['maxBytes']] : []);
      return ['title' => 'Text', 'items' => [['id' => 'item-1', 'title' => 'Text', 'slug' => 'text', 'parent' => null, 'order' => 0, 'content' => "[$text]"]]];
    } catch (\Throwable $e) { return ['error' => $e->getMessage()]; }
  }
}
