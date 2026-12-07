<?php
// Says what the site sells (mirrors src/nodejs/index.js)
class FxDescribePlugin {
  /** Implements hook describe.before. */
  public function describeBefore($ctx) {
    $s = $ctx->subject;
    if (!empty($s['page']) && $s['page']['id'] === 'bad') { $s['graph'] = 'not a graph'; return $s; }
    $s['graph'][] = ['@type' => 'Service', 'name' => 'Site setup', 'description' => '</script><b>x</b>', 'offers' => ['@type' => 'Offer', 'price' => '75', 'priceCurrency' => 'USD']];
    return $s;
  }
  /** Implements hook describe.after. */
  public function describeAfter($ctx) {
    $ctx->log->info('fx-describe saw ' . implode(',', array_map(fn($n) => $n['@type'], $ctx->subject['graph'])));
    return null;
  }
}
