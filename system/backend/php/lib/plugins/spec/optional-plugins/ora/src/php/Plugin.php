<?php
// ora (PHP). Mirrors src/nodejs/index.js. Fills the result audit.ora of the core contract insights.check.
class OraPlugin {
  const NAME = 'audit.ora';
  const API = 'https://ora.ai/api';
  // ora scores a site while the request waits; most take a few seconds
  const TIMEOUT_MS = 55000;
  const ADDRESS = '~^https?://([a-z0-9-]+(?:\.[a-z0-9-]+)+)(?::\d+)?(/[^\s?#]*)?(?:[?#]\S*)?$~iD';

  private static function none($reason) { return ['status' => 'unavailable', 'reason' => $reason, 'checkedAt' => null, 'findings' => []]; }
  // ora's own colors: A is green, B and C are amber, the rest red
  private static function tone($grade) { return preg_match('/^a/i', $grade) ? 'good' : (preg_match('/^[bc]/i', $grade) ? 'fair' : 'poor'); }
  private static function reasonFor($status) { return $status === 429 ? 'rate-limited' : ($status === 404 ? 'not-scanned' : 'failed'); }
  private static function answer($result) { return ['results' => [self::NAME => $result]]; }
  /** Milliseconds since the epoch as Date#toISOString() writes them. */
  private static function iso($ms) { return gmdate('Y-m-d\TH:i:s', intdiv((int) $ms, 1000)) . sprintf('.%03dZ', ((int) $ms) % 1000); }

  private static function ask($ctx, $host) {
    // a result younger than 6 hours is returned as it is; an older one is scanned again
    $res = $ctx->fetch(self::API . '/scan?format=audit', ['method' => 'POST', 'headers' => ['content-type' => 'application/json', 'accept' => 'application/json'], 'body' => json_encode(['url' => $host], JSON_UNESCAPED_SLASHES), 'timeoutMs' => self::TIMEOUT_MS]);
    if ($res['status'] === 429) {
      // out of scans for today: the last score ora has is still worth showing
      $res = $ctx->fetch(self::API . "/score/$host?format=audit", ['headers' => ['accept' => 'application/json'], 'timeoutMs' => self::TIMEOUT_MS]);
      if ($res['status'] === 404) { return ['status' => 429, 'body' => null]; }
    }
    return ['status' => $res['status'], 'body' => $res['status'] < 300 ? $res['json'] : null];
  }

  /**
   * Implements contract insights.check, operation check.
   *
   * Answers audit.ora: the last saved score, or a new one from ora.ai when input.fresh is set. ora scores a whole
   * host, so a site in a folder of a host it shares is never given that host's score.
   *
   * @param object $ctx
   * @param array $input  url?: the site's public address; fresh?: true
   * @return array  results: audit.ora: status, reason?, checkedAt, findings, summary?
   */
  public function insightsCheckCheck($ctx, $input) {
    $url = (string) (($input['url'] ?? '') ?: (($ctx->site['hasUrl'] ?? false) ? $ctx->site['url'] : ''));
    if (!preg_match(self::ADDRESS, $url, $parts)) { return self::answer(self::none('no-address')); }
    if ((($parts[2] ?? '') ?: '/') !== '/') { return self::answer(self::none('whole-host')); }
    if (($input['fresh'] ?? null) !== true) {
      $saved = $ctx->storage->read('last');
      return self::answer(is_array($saved) && ($saved['url'] ?? null) === $url ? ['status' => $saved['status'], 'checkedAt' => $saved['checkedAt'], 'findings' => [], 'summary' => $saved['summary']] : self::none('not-checked'));
    }
    $host = strtolower($parts[1]);
    try { $got = self::ask($ctx, $host); } catch (\Throwable $e) {
      $ctx->log->warn('ora.ai: ' . $e->getMessage());
      return self::answer(self::none('failed'));
    }
    $score = $got['body']['score'] ?? null;
    if (!is_int($score) && !is_float($score)) {
      $ctx->log->warn("ora.ai answered {$got['status']} for $host");
      return self::answer(self::none(self::reasonFor($got['status'])));
    }
    $grade = substr((string) ($got['body']['grade'] ?? ''), 0, 3);
    $at = (string) ($got['body']['scannedAt'] ?? '');
    $analysis = $got['body']['analysisStatus'] ?? '';
    $last = [
      'url' => $url,
      'status' => $analysis && $analysis !== 'complete' ? 'partial' : 'ok',
      'checkedAt' => preg_match('/^\d{4}-\d\d-\d\dT/', $at) ? $at : self::iso($ctx->now()),
      'summary' => ['url' => $url, 'report' => "https://ora.ai/score/$host", 'scores' => [['id' => 'agent-readiness', 'title' => 'Agent readiness', 'value' => (int) round($score), 'max' => 100, 'grade' => $grade, 'tone' => self::tone($grade)]]],
    ];
    $ctx->storage->write('last', $last);
    return self::answer(['status' => $last['status'], 'checkedAt' => $last['checkedAt'], 'findings' => [], 'summary' => $last['summary']]);
  }
}
