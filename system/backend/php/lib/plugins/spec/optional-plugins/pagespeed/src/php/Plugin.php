<?php
// PageSpeed (PHP). Mirrors src/nodejs/index.js. Fills the result audit.pagespeed of the core contract insights.check.
class PagespeedPlugin {
  const NAME = 'audit.pagespeed';
  // only what is shown: the whole answer is several hundred kilobytes
  const FIELDS = 'analysisUTCTimestamp%2ClighthouseResult%28fetchTime%2CruntimeError%2Ccategories%29';
  const CATEGORIES = [['performance', 'Performance'], ['accessibility', 'Accessibility'], ['best-practices', 'Best practices'], ['seo', 'SEO']];
  const API = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?strategy=MOBILE&category=PERFORMANCE&category=ACCESSIBILITY&category=BEST_PRACTICES&category=SEO&fields=';
  const ADDRESS = '~^https?://[a-z0-9-]+(?:\.[a-z0-9-]+)+(?::\d+)?(?:[/?#]\S*)?$~iD';

  private static function none($reason) { return ['status' => 'unavailable', 'reason' => $reason, 'checkedAt' => null, 'findings' => []]; }
  private static function answer($result) { return ['results' => [self::NAME => $result]]; }
  // Lighthouse's own bands
  private static function tone($value) { return $value >= 90 ? 'good' : ($value >= 50 ? 'fair' : 'poor'); }
  // 400 also means a key Google does not know: it names the key in its message
  private static function reasonFor($status, $body) {
    if ($status === 429) { return 'rate-limited'; }
    $message = (string) ($body['error']['message'] ?? '');
    if ($status === 401 || $status === 403 || ($status === 400 && preg_match('/api key/i', $message))) { return 'key'; }
    return $status === 400 || $status === 500 ? 'unreachable' : 'failed';
  }
  /** Milliseconds since the epoch as Date#toISOString() writes them. */
  private static function iso($ms) { return gmdate('Y-m-d\TH:i:s', intdiv((int) $ms, 1000)) . sprintf('.%03dZ', ((int) $ms) % 1000); }

  /**
   * Implements contract insights.check, operation check.
   *
   * Answers audit.pagespeed: the last saved scores, or new ones from Google when input.fresh is set. Google runs
   * Lighthouse while the request waits, which can take up to a minute.
   *
   * @param object $ctx
   * @param array $input  url?: the site's public address; fresh?: true
   * @return array  results: audit.pagespeed: status, reason?, checkedAt, findings, summary?
   */
  public function insightsCheckCheck($ctx, $input) {
    $url = (string) (($input['url'] ?? '') ?: (($ctx->site['hasUrl'] ?? false) ? $ctx->site['url'] : ''));
    if (!preg_match(self::ADDRESS, $url)) { return self::answer(self::none('no-address')); }
    if (($input['fresh'] ?? null) !== true) {
      $saved = $ctx->storage->read('last');
      return self::answer(is_array($saved) && ($saved['url'] ?? null) === $url ? ['status' => $saved['status'], 'checkedAt' => $saved['checkedAt'], 'findings' => [], 'summary' => $saved['summary']] : self::none('not-checked'));
    }
    try {
      // the key travels in a header, so it is in no address a proxy or an error could write down
      $res = $ctx->fetch(self::API . self::FIELDS . '&url=' . rawurlencode($url), ['headers' => ['accept' => 'application/json', 'x-goog-api-key' => (string) ($ctx->settings['apiKey'] ?? '')], 'timeoutMs' => 55000]);
    } catch (\Throwable $e) {
      $ctx->log->warn('PageSpeed: ' . $e->getMessage());
      return self::answer(self::none('failed'));
    }
    if ($res['status'] !== 200) {
      $ctx->log->warn("PageSpeed answered {$res['status']}");
      return self::answer(self::none(self::reasonFor($res['status'], $res['json'])));
    }
    $report = $res['json']['lighthouseResult'] ?? [];
    $scores = [];
    foreach (self::CATEGORIES as [$id, $title]) {
      $score = $report['categories'][$id]['score'] ?? null;
      if (!is_int($score) && !is_float($score)) { continue; }
      $value = (int) round($score * 100);
      $scores[] = ['id' => $id, 'title' => $title, 'value' => $value, 'max' => 100, 'tone' => self::tone($value)];
    }
    if (!$scores) { return self::answer(self::none(!empty($report['runtimeError']) ? 'unreachable' : 'failed')); }
    $at = (string) (($report['fetchTime'] ?? '') ?: ($res['json']['analysisUTCTimestamp'] ?? ''));
    $last = [
      'url' => $url,
      'status' => count($scores) === count(self::CATEGORIES) ? 'ok' : 'partial',
      'checkedAt' => preg_match('/^\d{4}-\d\d-\d\dT/', $at) ? $at : self::iso($ctx->now()),
      'summary' => ['url' => $url, 'report' => 'https://pagespeed.web.dev/analysis?url=' . rawurlencode($url), 'device' => 'phone', 'scores' => $scores],
    ];
    $ctx->storage->write('last', $last);
    return self::answer(['status' => $last['status'], 'checkedAt' => $last['checkedAt'], 'findings' => [], 'summary' => $last['summary']]);
  }
}
