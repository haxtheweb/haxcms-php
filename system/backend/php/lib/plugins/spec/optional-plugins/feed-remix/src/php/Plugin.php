<?php
// Feed remix (PHP). Mirrors src/nodejs/index.js; both must answer the same.
require_once __DIR__ . '/FeedRemixReader.php';

class FeedRemixPlugin {
  const MAX_FEEDS = 30;
  const TIMEOUT = 5000;
  // feeds are read one after another here, so a visitor waits no longer than this; the rest are read for the next one
  const BUDGET = 8000;
  const FIELDS = [
    ['name' => 'title', 'title' => 'Title', 'type' => 'text'],
    ['name' => 'description', 'title' => 'Description', 'type' => 'text'],
    ['name' => 'url', 'title' => 'Link', 'type' => 'link'],
    ['name' => 'source', 'title' => 'Feed', 'type' => 'text'],
    ['name' => 'author', 'title' => 'Author', 'type' => 'text'],
    ['name' => 'created', 'title' => 'Date', 'type' => 'date'],
    ['name' => 'tags', 'title' => 'Tags', 'type' => 'tags'],
  ];

  private function lines($v) {
    $out = [];
    foreach (explode("\n", (string) ($v ?? '')) as $l) { $l = trim($l); if ($l !== '' && !in_array($l, $out, true)) { $out[] = $l; } }
    return $out;
  }
  private function hostOf($url) { return preg_match('#^https?://([^/?\#]*)#i', $url, $m) ? strtolower($m[1]) : $url; }
  private function minutesOf($settings) { $n = is_numeric($settings['minutes'] ?? null) ? (int) floor($settings['minutes'] + 0) : 0; return $n >= 15 && $n <= 10080 ? $n : 60; }
  private function iso($ms) { return gmdate('Y-m-d\TH:i:s', intdiv((int) $ms, 1000)) . sprintf('.%03dZ', ((int) $ms) % 1000); }
  /** What is kept, for the feeds in the settings now: [address, title, items, checkedAt, error] each. */
  private function keptOf($ctx, $stored) {
    $out = [];
    foreach (array_slice($this->lines($ctx->settings['feeds'] ?? ''), 0, self::MAX_FEEDS) as $address) {
      $kept = is_array($stored) && is_array($stored[$address] ?? null) ? $stored[$address] : [];
      $out[] = array_merge(['title' => $this->hostOf($address), 'items' => [], 'checkedAt' => 0, 'error' => ''], $kept, ['address' => $address]);
    }
    return $out;
  }

  /** Read one feed. What went wrong is said in words for the person who added it; the address stays in the log. */
  private function read($ctx, $address) {
    try {
      $res = $ctx->fetch($address, ['timeoutMs' => self::TIMEOUT, 'headers' => ['accept' => 'application/rss+xml, application/atom+xml, application/xml;q=0.9, text/xml;q=0.8']]);
      if ($res['status'] !== 200) { return ['error' => "The feed answered with {$res['status']}"]; }
      return FeedRemixReader::readFeed(FeedRemixReader::textOf((string) $res['body']), $this->hostOf($address));
    } catch (\Throwable $e) {
      $ctx->log->warn("$address: {$e->getMessage()}");
      return ['error' => str_contains($e->getMessage(), '(redirected)') ? 'The feed has moved to another site; use its new address' : 'The feed could not be reached'];
    }
  }
  /**
   * Read the feeds that are due, or all of them. Each is marked as checked before it is fetched, so people arriving together
   * don't all fetch it, and a feed that is down is tried once per interval. Its last good posts stay.
   */
  private function refresh($ctx, $force) {
    $every = $this->minutesOf($ctx->settings) * 60000;
    $started = $ctx->now();
    $isDue = function ($f) use ($force, $started, $every) { return $force || $started - $f['checkedAt'] >= $every; };
    $count = 0;
    foreach (array_filter($this->keptOf($ctx, $ctx->storage->read('feeds')), $isDue) as $f) {
      $now = $ctx->now();
      if (!$force && $now - $started > self::BUDGET) { break; }
      $address = $f['address'];
      $mine = false;
      $ctx->storage->update('feeds', function ($stored) use ($ctx, $address, $isDue, $now, &$mine) {
        $next = [];
        // feeds no longer in the settings go here
        foreach ($this->keptOf($ctx, $stored) as $k) {
          if ($k['address'] === $address && $isDue($k)) { $mine = true; $k['checkedAt'] = $now; }
          $at = $k['address'];
          unset($k['address']);
          $next[$at] = $k;
        }
        return $next;
      });
      if (!$mine) { continue; }
      $count++;
      $said = $this->read($ctx, $address);
      $ctx->storage->update('feeds', function ($stored) use ($address, $said) {
        $next = is_array($stored) ? $stored : [];
        if (isset($next[$address])) { $next[$address] = array_merge($next[$address], isset($said['error']) ? ['error' => $said['error']] : ['title' => $said['title'], 'items' => $said['items'], 'error' => '']); }
        return $next;
      });
    }
    return $count;
  }

  /**
   * Implements operation feedRemixScreen.
   *
   * The screen under the settings: each feed with how many posts it has, when it was last checked and what is wrong with it, and Refresh.
   *
   * @param object $ctx
   * @return array  a screen document (schema/admin-screen.schema.json)
   */
  public function feedRemixScreen($ctx) {
    $feeds = $this->keptOf($ctx, $ctx->storage->read('feeds'));
    $rows = array_map(function ($f) {
      return ['address' => $f['address'], 'title' => $f['title'], 'posts' => (string) count($f['items']), 'checked' => $f['checkedAt'] ? $this->iso($f['checkedAt']) : null, 'state' => $f['error'] !== '' ? $f['error'] : ($f['checkedAt'] ? 'Working' : 'Not read yet')];
    }, $feeds);
    return [
      'title' => 'Feed remix',
      'query' => (object) [],
      'blocks' => array_merge($feeds ? [] : [['type' => 'notice', 'level' => 'info', 'text' => 'Add the address of a feed above and save. Then add the Feed remix view to a page.']], [
        ['type' => 'stats', 'items' => [['label' => 'Feeds', 'value' => count($feeds)], ['label' => 'Posts', 'value' => array_sum(array_map(function ($f) { return count($f['items']); }, $feeds))]]],
        ['type' => 'table', 'caption' => 'Feeds', 'columns' => [['key' => 'title', 'label' => 'Feed'], ['key' => 'address', 'label' => 'Address', 'kind' => 'code'], ['key' => 'posts', 'label' => 'Posts'], ['key' => 'checked', 'label' => 'Last checked', 'kind' => 'time'], ['key' => 'state', 'label' => 'State']], 'rowKey' => 'address', 'rows' => $rows],
        ['type' => 'actions', 'items' => [['id' => 'refresh', 'operation' => 'feedRemixRefresh', 'icon' => 'icons:refresh', 'label' => 'Refresh']]],
      ]),
    ];
  }
  /**
   * Implements operation feedRemixRefresh.
   *
   * Reads every feed again now, whatever its age, and has views write the files static copies read.
   *
   * @param object $ctx
   * @return array  { message }
   */
  public function feedRemixRefresh($ctx) {
    $count = $this->refresh($ctx, true);
    $ctx->contracts->call('views.snapshots', 'write', [], ['plugin' => 'views']);
    $failed = count(array_filter($this->keptOf($ctx, $ctx->storage->read('feeds')), function ($f) { return $f['error'] !== ''; }));
    return ['message' => $failed ? 'Read ' . ($count - $failed) . " of $count feeds; the list says what is wrong with the rest" : "Read $count " . ($count === 1 ? 'feed' : 'feeds')];
  }

  /**
   * Implements contract views.source, operation describe.
   *
   * Offers one source, the posts of every feed together, with the fields a view can show, filter and sort by.
   *
   * @param object $ctx
   * @return array  { title, sources }
   */
  public function viewsSourceDescribe($ctx) { return ['title' => 'Feed remix', 'sources' => [['id' => 'posts', 'title' => 'Posts from feeds', 'fields' => self::FIELDS]]]; }
  /**
   * Implements contract views.source, operation records.
   *
   * Every post of the feeds in the settings, newest first, one that is in two feeds listed once. Feeds that are due are read first, except while files are being written.
   *
   * @param object $ctx
   * @return array  { records }
   */
  public function viewsSourceRecords($ctx, $input) {
    if (!empty($input['live'])) { $this->refresh($ctx, false); }
    $now = $this->iso($ctx->now());
    $seen = [];
    $records = [];
    foreach ($this->keptOf($ctx, $ctx->storage->read('feeds')) as $f) {
      foreach ($f['items'] as $item) {
        $key = $item['url'] !== '' ? $item['url'] : $item['id'];
        if (isset($seen["u$key"])) { continue; }
        $seen["u$key"] = true;
        // a post dated ahead would sit on top until its day comes
        if (strcmp($item['created'], $now) > 0) { $item['created'] = $now; }
        $records[] = $item;
      }
    }
    usort($records, function ($a, $b) { return strcmp($b['created'], $a['created']); });
    return ['records' => $records];
  }

  /**
   * Implements hook config.before.save.
   *
   * Keeps one web address per line, each once, and refuses anything else by naming the line.
   *
   * @param object $ctx
   * @return array|null  the settings, tidied, or nothing when they are not these
   */
  public function configBeforeSave($ctx) {
    $subject = $ctx->subject;
    if (($subject['plugin'] ?? '') !== 'feed-remix' || !isset($subject['values']['feeds'])) { return null; }
    $feeds = $this->lines($subject['values']['feeds']);
    foreach ($feeds as $l) {
      if (!preg_match('~^https?://[^\s/?#@"\'<>]+([/?#][^\s"\'<>]*)?$~iuD', $l) || mb_strlen($l, 'UTF-8') > 2000) { return $ctx->veto('"' . mb_substr($l, 0, 80, 'UTF-8') . '" is not a web address; write one per line, like https://example.com/feed.xml', 422); }
    }
    if (count($feeds) > self::MAX_FEEDS) { return $ctx->veto('A site can bring together at most ' . self::MAX_FEEDS . ' feeds', 422); }
    $subject['values']['feeds'] = implode("\n", $feeds);
    return $subject;
  }
  /**
   * Implements hook config.after.save.
   *
   * Reads feeds that were just added, so their posts are there before anyone opens a page.
   *
   * @param object $ctx
   * @return void
   */
  public function configAfterSave($ctx) {
    if (($ctx->subject['plugin'] ?? '') === 'feed-remix' && $this->refresh($ctx, false)) { $ctx->contracts->call('views.snapshots', 'write', [], ['plugin' => 'views']); }
  }
}
