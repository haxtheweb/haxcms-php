<?php
// Mirrors src/nodejs/index.js: reads its upload with ctx->archive.
class FxArchivePlugin {
  public function importPlatformConvert($ctx, $input) {
    try {
      $file = $input['files'][0] ?? null;
      if (isset($input['inside'])) { $file['inside'] = $input['inside']; }
      $options = $input['options'] ?? [];
      $out = [];
      foreach ($ctx->archive->list($file, $options) as $name => $size) { $out[] = "$name=$size"; }
      foreach ($ctx->archive->read($file, ['match' => $input['match'] ?? '.*'] + $options) as $name => $data) { $out[] = "$name:$data"; }
      return ['title' => 'Archive', 'items' => [['id' => 'item-1', 'title' => 'Archive', 'slug' => 'archive', 'parent' => null, 'order' => 0, 'content' => implode('|', $out)]]];
    } catch (\Throwable $e) { return ['error' => $e->getMessage()]; }
  }
}
