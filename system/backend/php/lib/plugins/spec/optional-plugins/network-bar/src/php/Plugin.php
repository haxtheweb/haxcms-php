<?php
/**
 * Copyright 2026 The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 *
 * HAX network bar (mirrors src/nodejs/index.js). Invariants:
 * - it only adds to the page: one style in the head and one bar first in the body, the same bytes on every page and
 *   in every mode (live, preview, publish), so a published copy matches the live site;
 * - nothing from settings, the site or the request goes into the output;
 * - the bar is core's hax-network-bar, loaded by the autoloader from the shared build like any other tag; the plugin
 *   ships no front-end code.
 */
class NetworkBarPlugin {
  /**
   * Until its code runs, the pinned bar holds its 65px at the top of the page, over a theme's pinned header
   * (--ddd-z-sticky) and its content. Same bytes as the Node runtime.
   */
  const PLACE_STYLE = '<style data-hax-network-bar>hax-network-bar[pinned]{display:flow-root;position:sticky;top:0;z-index:1000;min-height:65px}</style>';

  /** The bar, pinned to the top of the page. Same bytes as the Node runtime. */
  const BAR = '<hax-network-bar pinned></hax-network-bar>';

  /**
   * Implements hook render.before.head.
   *
   * Adds the style that holds the bar's place at the top of the page before its code loads, so the page doesn't
   * shift when it does.
   */
  public function renderBeforeHead($ctx) {
    $out = $ctx->subject;
    $out['head'][] = self::PLACE_STYLE;
    return $out;
  }

  /**
   * Implements hook render.before.body.
   *
   * Puts the HAX network bar first in the body, above the site's theme. The bar marks which network property the
   * page is on from its address, and keeps --haxcms-top-offset on the page at its height so pinned headers sit
   * under it.
   */
  public function renderBeforeBody($ctx) {
    $out = $ctx->subject;
    array_unshift($out['body']['start'], self::BAR);
    return $out;
  }
}
