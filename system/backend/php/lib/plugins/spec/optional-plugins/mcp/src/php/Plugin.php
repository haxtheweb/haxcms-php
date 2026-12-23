<?php
// MCP access (PHP). Mirrors src/nodejs/index.js.
// Tokens come from the oauth plugin: this plugin only says what an MCP token is for (describe) and what it may call
// (check). The oauth plugin verifies the token and passes the grant on in the x-hax-oauth-grant header.
class McpPlugin {
  const GRANT_HEADER = 'x-hax-oauth-grant';
  const READ = 'mcp:read';
  const WRITE = 'mcp:write';

  private function writesAllowed($ctx) { return ($ctx->settings['readOnly'] ?? true) === false; }
  private function isWrite($method) { return strtoupper((string) ($method ?: 'GET')) !== 'GET'; }

  /** The grant the oauth plugin verified for this request, or null (it removes any copy a client sends). */
  private function grantOf($ctx, $req) {
    $g = json_decode((string) ($req['headers'][self::GRANT_HEADER] ?? 'null'), true);
    if (!is_array($g) || ($g['resource'] ?? null) !== ($ctx->settings['serverUrl'] ?? null) || !in_array(self::READ, $g['scopes'] ?? [], true)) { return null; }
    return $g;
  }

  // What a token may reach on core's own routes. Anything not named here is refused, so a route core gains later stays
  // closed to agents until someone decides otherwise. Settings that hold keys, plugins, themes and accounts are never
  // among them; a site's own API is, with the write scope for changes.
  const SYSTEM_READS = '#^(|openapi.*|session|session/user|session/connection-settings|sites(/.*)?|archived-sites|jobs(/.*)?|status|system/version|entities(/.*)?|schemas|themes|blocks|skeletons(/.*)?|languages(/.*)?|integrations/app-store(/.*)?|configuration/(media|localization|performance)|plugins(/contributions|/openapi\.(json|yaml))?)$#D';
  const SYSTEM_WRITES = '#^(sites(/.*)?|archived-sites/.*|site/import/.*|actions/.*|jobs/[^/]+/cancel)$#D';

  /** Whether a core route is one MCP offers. Compared in lower case: a backend may match routes in any case. */
  // what a token approved for one site may read on the system API, besides that site's own entry
  const SITE_BOUND_READS = '#^(session|session/user|session/connection-settings)$#D';
  private static function offered($path, $write) {
    $p = rtrim(strtolower((string) $path), '/');
    // Security (routes): an address is one API's or the other's. One that names both could be read here as a site
    // route and served as a system route, so it is offered as neither
    if (preg_match_all('#/(?:system|x)/api(?=/|$)#D', $p) !== 1) { return false; }
    if (preg_match('#^/x/api(/|$)#', $p)) { return !preg_match('#^/x/api/v1/plugins/#', $p) || (!$write && preg_match('#/plugins/(contributions|openapi\.(json|yaml))$#D', $p) === 1); }
    return preg_match('#^/system/api(?:/v1)?(?:/(.*))?$#D', $p, $m) === 1 && preg_match($write ? self::SYSTEM_WRITES : self::SYSTEM_READS, $m[1] ?? '') === 1;
  }

  /**
   * Implements contract oauth.resource, operation describe.
   *
   * Names the haxcms-mcp server URL as the audience tokens are issued for, with mcp:read always and mcp:write only when this instance allows writes.
   *
   * @param object $ctx    Platform context (spec/13); settings.serverUrl, readOnly.
   * @param array  $input  Unused.
   * @return array  [resource, title, scopes], or [error] when the server URL is not set.
   */
  public function oauthResourceDescribe($ctx, $input) {
    if (empty($ctx->settings['serverUrl'])) { return ['error' => 'serverUrl is not set']; }
    $scopes = [['scope' => self::READ, 'title' => 'Read your sites', 'description' => 'See your sites, pages, files and settings, as you can', 'write' => false]];
    if ($this->writesAllowed($ctx)) { $scopes[] = ['scope' => self::WRITE, 'title' => 'Change your sites', 'description' => 'Create, edit and delete pages, files and sites, as you can', 'write' => true]; }
    return ['resource' => $ctx->settings['serverUrl'], 'title' => 'MCP (AI agents)', 'scopes' => $scopes];
  }

  /**
   * Implements contract oauth.resource, operation check.
   *
   * Decides what an MCP token may call: reads need mcp:read; writes need mcp:write and an instance that allows writes; a plugin operation must be marked x-hax-mcp; a token bound to a site stays on that site.
   *
   * @param object $ctx    Platform context (spec/13); settings.readOnly; site.
   * @param array  $input  [grant => [scopes, site], request => [operationId, method, path, plugin]].
   * @return array  [allow => true] or [allow => false, message].
   */
  public function oauthResourceCheck($ctx, $input) {
    $g = $input['grant'] ?? [];
    $r = $input['request'] ?? [];
    $scopes = $g['scopes'] ?? [];
    if (!in_array(self::READ, $scopes, true)) { return ['allow' => false, 'message' => 'this token has no mcp:read scope']; }
    if (($r['operationId'] ?? null) === 'mcpDiscovery') { return ['allow' => true]; }
    if ($this->isWrite($r['method'] ?? null) && !($this->writesAllowed($ctx) && in_array(self::WRITE, $scopes, true))) { return ['allow' => false, 'message' => 'this MCP token is read-only']; }
    if (!empty($r['plugin'])) {
      $op = null;
      foreach ($ctx->plugins->operations([]) as $o) { if ($o['operationId'] === ($r['operationId'] ?? null)) { $op = $o; } }
      if (!$op || empty($op['mcp'])) { return ['allow' => false, 'message' => (($r['operationId'] ?? '') ?: 'this') . ' is not offered to MCP']; }
    } elseif (!self::offered($r['path'] ?? '', $this->isWrite($r['method'] ?? null))) { return ['allow' => false, 'message' => 'this is not offered to MCP']; }
    // Security (site-bound tokens): a token approved for one site reaches that site and nothing else. On the system
    // API it reads its own session and its own site's entry and never writes. On a site's API the site has to be
    // known and be its own: a request that names no site is refused, never guessed
    if (!empty($g['site'])) {
      $refuse = ['allow' => false, 'message' => 'this MCP token is for the site ' . $g['site']];
      $want = strtolower((string) $g['site']);
      if (preg_match('#^/system/api(?:/v1)?(?:/(.*))?$#D', rtrim(strtolower((string) ($r['path'] ?? '')), '/'), $m) === 1) {
        $route = $m[1] ?? '';
        if ($this->isWrite($r['method'] ?? null) || !(preg_match(self::SITE_BOUND_READS, $route) === 1 || $route === "sites/$want" || strpos($route, "sites/$want/") === 0)) { return $refuse; }
      } else {
        $site = $ctx->site;
        // the site the request is for; the site in context stands for it when the request does not say
        $asked = $r['site'] ?? null;
        $known = $site ? [$site['name'] ?? null, $site['id'] ?? null] : [];
        $here = array_merge([$asked], !$asked || in_array($asked, $known, true) ? $known : []);
        $here = array_map(fn($x) => strtolower((string) $x), array_filter($here, fn($x) => $x !== null && $x !== ''));
        if (!in_array($want, $here, true)) { return $refuse; }
      }
    }
    return ['allow' => true];
  }

  /**
   * Implements operation mcpDiscovery.
   *
   * Tells the MCP server what the calling token may use: the operations marked x-hax-mcp within its read-only state, and every plugin's prompts.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  headers[x-hax-oauth-grant]: set by the oauth plugin for a valid MCP token.
   * @return array  [site, readOnly, scopes, operations, prompts], or [status => 401, body => [error]].
   */
  public function mcpDiscovery($ctx, $req) {
    $g = $this->grantOf($ctx, $req);
    if (!$g) { return ['status' => 401, 'body' => ['error' => 'an MCP token from the oauth plugin is required']]; }
    $readOnly = !($this->writesAllowed($ctx) && in_array(self::WRITE, $g['scopes'], true));
    $ops = [];
    foreach ($ctx->plugins->operations(['mcp' => true]) as $op) {
      if (!$readOnly || !$this->isWrite($op['method'])) { $ops[] = ['plugin' => $op['plugin'], 'operationId' => $op['operationId'], 'method' => $op['method'], 'path' => $op['path'], 'summary' => $op['summary']]; }
    }
    $prompts = [];
    foreach ($ctx->plugins->prompts() as $p) {
      if (($p['mcp'] ?? true) !== false) { $prompts[] = ['plugin' => $p['plugin'], 'id' => $p['id'], 'title' => $p['title'], 'prompt' => $p['prompt']]; }
    }
    return ['site' => $g['site'] ?? null, 'readOnly' => $readOnly, 'scopes' => $g['scopes'], 'operations' => $ops, 'prompts' => $prompts];
  }
}
