<?php
// Publish scheduler (PHP). Mirrors src/nodejs/index.js.
class PublishSchedulerPlugin {
  const NS = 'publish-scheduler';
  // how long a page cache may keep a page (spec/06): a page rendered this close to a change is not kept
  const CACHED_MS = 600000;
  private static function mine($p) { return $p['metadata']['plugins'][self::NS] ?? []; }
  private static function parse($v) {
    try { return new \DateTimeImmutable((string) $v, new \DateTimeZone('UTC')); } catch (\Throwable $e) { return null; }
  }
  private static function valid($v) { return $v === null || self::parse($v) !== null; }
  /** As Date#toISOString() writes it: UTC with milliseconds. */
  private static function iso($v) { return self::parse($v)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'); }
  private static function ms($v) { $d = self::parse($v); return $d ? $d->getTimestamp() * 1000 + (int) $d->format('v') : null; }

  // ---- times: typed and shown in the site's time zone ("2027-01-15 09:00"), kept as ISO date-times ----
  private static function zone($name) {
    try { return new \DateTimeZone((string) ($name ?: 'UTC')); } catch (\Throwable $e) { return null; }
  }
  private static function wall($iso, $zone) { return self::parse($iso)->setTimezone($zone)->format('Y-m-d H:i'); }
  /** "2027-01-15 09:00" in a zone as an ISO date-time; null for nothing typed, false for something that is not a time. */
  private static function typed($text, $zone) {
    $s = trim(is_scalar($text) ? (string) $text : '');
    if ($s === '') { return null; }
    if (!preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})$/', $s, $m)) { return false; }
    $d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', "{$m[1]} {$m[2]}", new \DateTimeZone('UTC'));
    if (!$d || $d->format('Y-m-d H:i') !== "{$m[1]} {$m[2]}") { return false; }
    // the zone's offset at that moment: twice, because the first guess may fall on the other side of a clock change
    $utc = $d->getTimestamp();
    $at = $utc;
    for ($i = 0; $i < 2; $i++) { $at = $utc - $zone->getOffset(new \DateTimeImmutable("@$at")); }
    return gmdate('Y-m-d\TH:i:s', $at) . '.000Z';
  }

  /** Keep the moment the next page is due, or null. */
  private function plan($ctx) {
    $times = [];
    foreach ($ctx->entities->list('page') as $p) {
      foreach (['publishAt', 'unpublishAt'] as $k) {
        $ms = !empty(self::mine($p)[$k]) ? self::ms(self::mine($p)[$k]) : null;
        if ($ms !== null) { $times[] = $ms; }
      }
    }
    $ctx->storage->write('next', ['at' => $times ? min($times) : null]);
  }

  /**
   * Implements hook config.before.save.
   *
   * Refuses a time zone that is not a known one.
   *
   * @param object $ctx  subject: the settings being saved (values).
   * @return array  the settings, or a veto.
   */
  public function configBeforeSave($ctx) {
    $z = $ctx->subject['values']['timeZone'] ?? '';
    if ($z && !self::zone($z)) { return $ctx->veto("\"$z\" is not a time zone; use one like America/New_York", 422); }
    return $ctx->subject;
  }

  /**
   * Implements hook render.before.
   *
   * When someone opens a page after a time has passed, publishes and unpublishes what is due before the page is
   * answered. In the last ten minutes before the next time, pages are kept out of the page cache, so no visitor gets
   * one that was kept from before the change.
   *
   * @param object $ctx  subject: the render context (mode, cacheable).
   * @return array|null  the context, not cacheable when a change is near.
   */
  public function renderBefore($ctx) {
    $c = $ctx->subject;
    if (($c['mode'] ?? null) !== 'dynamic') { return null; }
    $next = $ctx->storage->read('next');
    $at = is_array($next) ? ($next['at'] ?? null) : null;
    if (!$at) { return null; }
    if ($at <= $ctx->now()) { $this->publishDue($ctx); }
    elseif ($at - $ctx->now() > self::CACHED_MS) { return null; }
    $c['cacheable'] = false;
    return $c;
  }

  /**
   * Implements hook plugin.after.enable.
   *
   * Finds times already on the pages, so a site made from a copy keeps its schedule.
   *
   * @param object $ctx  subject: the plugin that was turned on.
   * @return void
   */
  public function pluginAfterEnable($ctx) {
    if (($ctx->subject['id'] ?? null) === self::NS && $ctx->site) { $this->plan($ctx); }
  }

  /**
   * Implements operation publishSchedulerScreen.
   *
   * The screen Configure opens: fields to set a page's times, and the pages that have one.
   *
   * @param object $ctx
   * @param array $req  query: the values typed so far (page, publishAt, unpublishAt).
   * @return array  a screen document (schema/admin-screen.schema.json).
   */
  public function publishSchedulerScreen($ctx, $req) {
    $q = $req['query'] ?? [];
    $zone = self::zone($ctx->settings['timeZone'] ?? 'UTC') ?: new \DateTimeZone('UTC');
    $value = function ($k) use ($q) { return is_scalar($q[$k] ?? null) ? (string) $q[$k] : ''; };
    $values = ['page' => $value('page'), 'publishAt' => $value('publishAt'), 'unpublishAt' => $value('unpublishAt')];
    $options = ['' => 'Choose a page'];
    $rows = [];
    foreach ($ctx->entities->list('page') as $p) {
      $title = ($p['title'] ?? '') !== '' ? $p['title'] : $p['id'];
      $options[$p['id']] = $title;
      $m = self::mine($p);
      if (empty($m['publishAt']) && empty($m['unpublishAt'])) { continue; }
      $rows[] = ['id' => $p['id'], 'page' => $title, 'now' => ($p['metadata']['published'] ?? null) === false ? 'Unpublished' : 'Published',
        'publish' => !empty($m['publishAt']) ? self::wall($m['publishAt'], $zone) : '', 'unpublish' => !empty($m['unpublishAt']) ? self::wall($m['unpublishAt'], $zone) : ''];
    }
    return [
      'title' => 'Publish scheduler',
      'description' => "Times are in {$zone->getName()}. A page changes when someone opens the site after its time, or within 15 minutes when nobody does.",
      'query' => $values,
      'blocks' => [
        ['type' => 'filters', 'fields' => [
          ['property' => 'page', 'title' => 'Page', 'inputMethod' => 'select', 'options' => $options],
          ['property' => 'publishAt', 'title' => 'Publish at', 'description' => 'Such as 2027-01-15 09:00; empty for none', 'inputMethod' => 'textfield'],
          ['property' => 'unpublishAt', 'title' => 'Unpublish at', 'description' => 'Such as 2027-02-01 17:00; empty for none', 'inputMethod' => 'textfield'],
        ], 'values' => $values],
        ['type' => 'actions', 'items' => [['id' => 'plan', 'label' => 'Set times', 'icon' => 'icons:schedule', 'variant' => 'primary', 'operation' => 'publishSchedulerPlan', 'filters' => true]]],
        ['type' => 'table', 'caption' => 'Scheduled pages', 'columns' => [['key' => 'page', 'label' => 'Page'], ['key' => 'now', 'label' => 'Now'], ['key' => 'publish', 'label' => 'Publish at'], ['key' => 'unpublish', 'label' => 'Unpublish at']], 'rows' => $rows, 'rowKey' => 'id', 'select' => true, 'empty' => 'No page has a time set.'],
        ['type' => 'actions', 'items' => [['id' => 'clear', 'label' => 'Clear times', 'icon' => 'icons:clear', 'operation' => 'publishSchedulerClear', 'selection' => 'required']]],
      ],
    ];
  }

  /**
   * Implements operation publishSchedulerPlan.
   *
   * Sets a page's times from the screen's fields.
   *
   * @param object $ctx
   * @param array $req  body.filters { page, publishAt, unpublishAt }, times as typed.
   * @return array  { message }, or a 404/409/422 response.
   */
  public function publishSchedulerPlan($ctx, $req) {
    $f = is_array($req['body']['filters'] ?? null) ? $req['body']['filters'] : [];
    $zone = self::zone($ctx->settings['timeZone'] ?? 'UTC') ?: new \DateTimeZone('UTC');
    $publishAt = self::typed($f['publishAt'] ?? '', $zone);
    $unpublishAt = self::typed($f['unpublishAt'] ?? '', $zone);
    if (empty($f['page'])) { return ['status' => 422, 'body' => ['error' => 'Choose a page first']]; }
    if ($publishAt === false || $unpublishAt === false) { return ['status' => 422, 'body' => ['error' => 'Write times like 2027-01-15 09:00']]; }
    $r = $this->publishSchedulerSet($ctx, ['params' => ['pageId' => (string) $f['page']], 'body' => ['publishAt' => $publishAt, 'unpublishAt' => $unpublishAt]]);
    return isset($r['status']) ? $r : ['message' => $publishAt || $unpublishAt ? 'Times set' : 'Times cleared'];
  }

  /**
   * Implements operation publishSchedulerClear.
   *
   * Clears the times of the pages checked on the screen.
   *
   * @param object $ctx
   * @param array $req  body.ids: page ids.
   * @return array  { message }.
   */
  public function publishSchedulerClear($ctx, $req) {
    $n = 0;
    foreach (is_array($req['body']['ids'] ?? null) ? $req['body']['ids'] : [] as $id) {
      $r = $this->publishSchedulerSet($ctx, ['params' => ['pageId' => (string) $id], 'body' => ['publishAt' => null, 'unpublishAt' => null]]);
      if (!isset($r['status'])) { $n++; }
    }
    return ['message' => "Cleared $n " . ($n === 1 ? 'page' : 'pages')];
  }

  /**
   * Implements operation publishSchedulerSet.
   *
   * Sets or clears a page's publishAt and unpublishAt times, stored in metadata.plugins.publish-scheduler.
   *
   * @param object $ctx
   * @param array $req  params.pageId and body { publishAt, unpublishAt }.
   * @return array  { pageId, publishAt, unpublishAt }, or a 404/409/422 response.
   */
  public function publishSchedulerSet($ctx, $req) {
    $page = $ctx->entities->get('page', $req['params']['pageId'] ?? null);
    if (!$page) { return ['status' => 404, 'body' => ['error' => 'no such page']]; }
    $b = $req['body'] ?? [];
    if (!self::valid($b['publishAt'] ?? null) || !self::valid($b['unpublishAt'] ?? null)) { return ['status' => 422, 'body' => ['error' => 'publishAt and unpublishAt are ISO date-times']]; }
    $next = self::mine($page);
    foreach (['publishAt', 'unpublishAt'] as $k) {
      if (!array_key_exists($k, $b)) { continue; }
      if ($b[$k]) { $next[$k] = self::iso($b[$k]); } else { unset($next[$k]); }
    }
    $page['metadata'] = $page['metadata'] ?? [];
    $page['metadata']['plugins'] = $page['metadata']['plugins'] ?? [];
    $page['metadata']['plugins'][self::NS] = (object) $next;
    $r = $ctx->entities->save('page', $page);
    if (!empty($r['veto'])) { return ['status' => 409, 'body' => ['error' => $r['veto']['message']]]; }
    $this->plan($ctx);
    return array_merge(['pageId' => $page['id']], $next);
  }

  /**
   * Implements operation publishSchedulerDue.
   *
   * Lists the pages that have a publish or unpublish time set.
   *
   * @param object $ctx
   * @return array  { pageId, title, publishAt, unpublishAt } per page.
   */
  public function publishSchedulerDue($ctx) {
    $out = [];
    foreach ($ctx->entities->list('page') as $p) {
      $m = self::mine($p);
      if (!empty($m['publishAt']) || !empty($m['unpublishAt'])) { $out[] = array_merge(['pageId' => $p['id'], 'title' => $p['title'] ?? null], $m); }
    }
    return $out;
  }

  /**
   * Implements schedule publish.
   *
   * Publishes and unpublishes the pages whose times have passed. Core calls it every 15 minutes, and render.before when
   * someone opens a page after a time has passed.
   *
   * @param object $ctx
   * @return array  { published, unpublished } counts.
   */
  public function publishDue($ctx) {
    $now = $ctx->now();
    $published = 0; $unpublished = 0;
    foreach ($ctx->entities->list('page') as $page) {
      $s = self::mine($page);
      $change = null;
      if (!empty($s['publishAt']) && self::ms($s['publishAt']) <= $now) { $change = true; unset($s['publishAt']); $published++; }
      if (!empty($s['unpublishAt']) && self::ms($s['unpublishAt']) <= $now) { $change = false; unset($s['unpublishAt']); $unpublished++; }
      if ($change === null) { continue; }
      $page['metadata'] = $page['metadata'] ?? [];
      $page['metadata']['published'] = $change;
      $page['metadata']['plugins'] = $page['metadata']['plugins'] ?? [];
      $page['metadata']['plugins'][self::NS] = (object) $s;
      $ctx->entities->save('page', $page);
    }
    $this->plan($ctx);
    if ($published || $unpublished) { $ctx->log->info("published $published, unpublished $unpublished"); }
    return ['published' => $published, 'unpublished' => $unpublished];
  }
}
