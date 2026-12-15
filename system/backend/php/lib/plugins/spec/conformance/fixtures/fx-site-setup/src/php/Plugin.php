<?php
// Logs where it was turned on; on a site it places one region record and takes it away again on disable
// (mirrors src/nodejs/index.js)
class FxSiteSetupPlugin {
  public function pluginAfterEnable($ctx) {
    $s = $ctx->subject;
    $ctx->log->info('fx-site-setup enabled scope=' . $s['scope'] . ' site=' . (($s['siteId'] ?? '') ?: '-'));
    if ($s['scope'] !== 'site' || empty($s['options']) || ($s['options']['place'] ?? true) === false) { return null; }
    if ($ctx->entities->get('region', 'fx-site-setup')) { return null; }
    $ctx->entities->save('region', ['id' => 'fx-site-setup', 'title' => 'Fixture region', 'metadata' => ['region' => $s['options']['region'], 'visibility' => 'everywhere', 'page' => null], 'content' => '<p>fixture</p>']);
    return null;
  }
  public function pluginAfterDisable($ctx) {
    $ctx->log->info('fx-site-setup disabled scope=' . $ctx->subject['scope']);
    $ctx->entities->delete('region', 'fx-site-setup');
    return null;
  }
}
