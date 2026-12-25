<?php
/**
 * Copyright 2026 The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 *
 * Remix with HAX button (mirrors src/nodejs/index.js). Invariants:
 * - it only ever writes or removes the one region record with REGION_ID, so regions a site owner made are never
 *   touched;
 * - turning it on again never adds a second button: a record already there is left as it is;
 * - turning it off removes that record even if the owner moved or edited it, since it exists only for this plugin;
 * - the lifecycle hooks answer for every plugin, so both act only when this one is turned on or off
 *   (haxtheweb/issues#3559 S97).
 */
class RemixButtonPlugin {
  const ID = 'remix-button';
  const REGION_ID = 'remix-with-hax';
  const REGION_CONTENT = '<site-remix-button></site-remix-button>';
  const REGIONS = ['footerPrimary', 'footerSecondary'];

  /**
   * Implements hook plugin.after.enable.
   *
   * Turned on for a site (the subscription is scoped to site), places the button's one region record in the chosen
   * footer region, after what is already there. A record already there is left as it is.
   */
  public function pluginAfterEnable($ctx) {
    if (($ctx->subject['id'] ?? '') !== self::ID) { return null; }
    $options = $ctx->subject['options'] ?? [];
    $region = in_array($options['region'] ?? null, self::REGIONS, true) ? $options['region'] : self::REGIONS[0];
    if ($ctx->entities->get('region', self::REGION_ID)) { return null; }
    $ctx->entities->save('region', [
      'id' => self::REGION_ID,
      'title' => 'Remix with HAX',
      'order' => 1000, // after what the owner put in the footer
      'metadata' => ['region' => $region, 'visibility' => 'everywhere', 'page' => null],
      'content' => self::REGION_CONTENT,
    ]);
    $ctx->log->info('remix-button placed in ' . $region);
    return null;
  }

  /**
   * Implements hook plugin.after.disable.
   *
   * Turned off for a site, removes the button's region record, wherever the owner moved it.
   */
  public function pluginAfterDisable($ctx) {
    if (($ctx->subject['id'] ?? '') !== self::ID) { return null; }
    $r = $ctx->entities->delete('region', self::REGION_ID);
    if (is_array($r) && !empty($r['deleted'])) { $ctx->log->info('remix-button removed'); }
    return null;
  }
}
