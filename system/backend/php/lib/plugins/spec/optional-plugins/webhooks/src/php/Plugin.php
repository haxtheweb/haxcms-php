<?php
// Webhooks (PHP). Mirrors src/nodejs/index.js. Every message is signed so receivers can tell it came from this site.
class WebhooksPlugin {
  private static function urls($ctx) {
    return array_values(array_filter(array_map('trim', explode("\n", (string) ($ctx->settings['endpoints'] ?? ''))), function ($u) { return $u !== ''; }));
  }
  private static function host($url) { return strtolower((string) parse_url($url, PHP_URL_HOST)); }
  /** Milliseconds since the epoch as Date#toISOString() writes them. */
  private static function iso($ms) { return gmdate('Y-m-d\TH:i:s', intdiv((int) $ms, 1000)) . sprintf('.%03dZ', ((int) $ms) % 1000); }

  /** The keys a record has, as JSON.stringify keeps them (a missing key stays out, a null stays in). */
  private static function pick($record, $keys) {
    $out = [];
    foreach ($keys as $k) { if (is_array($record) && array_key_exists($k, $record)) { $out[$k] = $record[$k]; } }
    return (object) $out;
  }

  private function send($ctx, $event, $data) {
    $body = json_encode(['event' => $event, 'site' => $ctx->site['id'], 'at' => self::iso($ctx->now()), 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $sig = 'sha256=' . hash_hmac('sha256', $body, (string) ($ctx->settings['secret'] ?? ''));
    foreach (self::urls($ctx) as $url) {
      try {
        $res = $ctx->fetch($url, ['method' => 'POST', 'headers' => ['content-type' => 'application/json', 'x-hax-event' => $event, 'x-hax-signature' => $sig], 'body' => $body]);
        if ($res['status'] < 200 || $res['status'] > 299) { $ctx->log->warn(self::host($url) . " answered {$res['status']} for $event"); }
      } catch (\Throwable $e) { $ctx->log->warn("$event to " . self::host($url) . ' failed: ' . $e->getMessage()); }
    }
    return null;
  }

  /**
   * Implements hook config.before.save.
   *
   * Refuses endpoints that are not https URLs or that point at private addresses.
   *
   * @param object $ctx  subject: the settings being saved (values); previous: the stored settings.
   * @return array  the settings, or a veto.
   */
  public function configBeforeSave($ctx) {
    foreach (array_filter(array_map('trim', explode("\n", (string) ($ctx->subject['values']['endpoints'] ?? ''))), function ($u) { return $u !== ''; }) as $u) {
      $parts = parse_url($u);
      if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) { return $ctx->veto("\"$u\" is not a URL", 422); }
      if (strtolower($parts['scheme']) !== 'https') { return $ctx->veto("$u: only https URLs", 422); }
      $host = strtolower($parts['host']);
      // a first check for the person saving; every send is checked again by core's guarded fetch (spec/08)
      if (preg_match('/^(localhost$|127\.|10\.|192\.168\.|169\.254\.|0\.|172\.(1[6-9]|2\d|3[01])\.|\[)/D', $host) || substr($host, -9) === '.internal' || substr($host, -6) === '.local') { return $ctx->veto("$u: private addresses are not allowed", 422); }
    }
    return $ctx->subject;
  }

  /**
   * Implements hook page.after.save.
   *
   * Sends a signed page.created or page.updated message to every endpoint. Detached, so a slow receiver never holds
   * up a save.
   *
   * @param object $ctx  subject: the saved page; previous: the page before the save (none for a new page).
   * @return null
   */
  public function pageAfterSave($ctx) {
    return $this->send($ctx, $ctx->previous ? 'page.updated' : 'page.created', self::pick($ctx->subject, ['id', 'title', 'slug']));
  }

  /**
   * Implements hook page.after.delete.
   *
   * Sends a signed page.deleted message to every endpoint. Detached.
   *
   * @param object $ctx  subject: the deleted page.
   * @return null
   */
  public function pageAfterDelete($ctx) { return $this->send($ctx, 'page.deleted', self::pick($ctx->subject, ['id'])); }

  /**
   * Implements hook manifest.after.save.
   *
   * Sends a signed site.updated message to every endpoint when the site manifest changes. Detached.
   *
   * @param object $ctx  subject: the saved manifest.
   * @return null
   */
  public function manifestAfterSave($ctx) { return $this->send($ctx, 'site.updated', self::pick($ctx->subject, ['title'])); }
}
