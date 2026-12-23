<?php
// Maintenance mode (PHP). Mirrors src/nodejs/index.js. Admins keep working; everyone else waits.
class MaintenanceModePlugin {
  private static function isAdmin($u) { return is_array($u) && in_array('admin', $u['roles'] ?? [], true); }
  private static function esc($s) { return strtr((string) $s, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;']); }

  /**
   * Implements hook rest.before.request.
   *
   * Refuses API requests from everyone but admins with a 503 while maintenance mode is on, so admins keep working
   * and everyone else waits.
   *
   * @param object $ctx  subject: the incoming request.
   * @return array  the request, or a veto.
   */
  public function restBeforeRequest($ctx) {
    if (empty($ctx->settings['on']) || self::isAdmin($ctx->user)) { return $ctx->subject; }
    return $ctx->veto('maintenance in progress; try again later', 503);
  }

  /**
   * Implements hook render.before.
   *
   * Answers dynamic page views from non-admins with a short noindex maintenance page showing the message setting,
   * while maintenance mode is on.
   *
   * @param object $ctx  subject: the render request (mode, page).
   * @return array|null  a respond() response, or null to render normally.
   */
  public function renderBefore($ctx) {
    if (empty($ctx->settings['on']) || self::isAdmin($ctx->user) || ($ctx->subject['mode'] ?? null) !== 'dynamic') { return null; }
    return $ctx->respond('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>Maintenance</title></head><body><main><h1>Back soon</h1><p>' . self::esc($ctx->settings['message'] ?? '') . '</p></main></body></html>');
  }

  /**
   * Implements hook schedule.before.run.
   *
   * Holds back every scheduled job while maintenance mode is on and pauseJobs is set.
   *
   * @param object $ctx  subject: the job about to run.
   * @return array  the job, or a veto.
   */
  public function scheduleBeforeRun($ctx) {
    if (!empty($ctx->settings['on']) && !empty($ctx->settings['pauseJobs'])) { return $ctx->veto('paused for maintenance'); }
    return $ctx->subject;
  }
}
