<?php
// OAuth 2.1 authorization server (PHP). Mirrors src/nodejs/index.js.
// Tokens are opaque random strings; only their SHA-256 is stored. Prefixes say what a string is:
// hax_ac_ authorization code, hax_at_ access token, hax_rt_ refresh token, hax_pt_ personal token.
class OauthPlugin {
  const GRANT_HEADER = 'x-hax-oauth-grant';
  // what a client that registers itself may store, and how many of them are kept (RFC 7591 registration is anonymous)
  const NAME_MAX = 100;
  const URI_MAX = 2000;
  const URIS_MAX = 5;
  const DYNAMIC_MAX = 200;
  const DAY = 86400000;

  private function hash($t) { return hash('sha256', (string) $t); }
  private function s256($v) { return rtrim(strtr(base64_encode(hash('sha256', (string) $v, true)), '+/', '-_'), '='); }
  private function rand($prefix) { return $prefix . bin2hex(random_bytes(24)); }
  private function newId($prefix) { return $prefix . bin2hex(random_bytes(8)); }
  private function fail($status, $error, $description) { return ['status' => $status, 'body' => ['error' => $error, 'error_description' => $description]]; }
  private function read($ctx, $id) { return $ctx->storage->read($id) ?: []; }
  // Security (tokens): a store is read, changed and written as one step (spec/04, storage.update), so two requests at
  // once can neither both spend one code or one refresh token, nor write back a list from before a revocation
  private function change($ctx, $id, callable $fn) { $ctx->storage->update($id, function ($stored) use ($fn) { return $fn(is_array($stored) ? array_values($stored) : []); }); }
  private function clean($v) { return trim(preg_replace('/ +/', ' ', preg_replace('/[\x00-\x1f\x7f]/', ' ', is_scalar($v) ? (string) $v : ''))); }
  private function words($s) { return array_values(array_filter(preg_split('/\s+/', (string) ($s ?? '')), fn($w) => $w !== '')); }
  private function issuerOf($ctx) { return rtrim((string) ($ctx->settings['issuer'] ?? ''), '/'); }
  private function userId($ctx) { return $ctx->user ? ($ctx->user['id'] ?? null) : null; }
  // what a resource and the grant header may see of a grant (never hashes, never other people's data)
  private function pub($g) { return ['id' => $g['id'], 'user' => $g['user'], 'client_id' => $g['client_id'], 'resource' => $g['resource'], 'scopes' => $g['scopes'], 'site' => $g['site']]; }
  // encodeURIComponent, so both runtimes build the same redirect
  private function encode($v) { return strtr(rawurlencode((string) $v), ['%21' => '!', '%2A' => '*', '%27' => "'", '%28' => '(', '%29' => ')']); }
  private function redirectWith($uri, $params) {
    $pairs = [];
    foreach ($params as $k => $v) { if ($v !== null && $v !== '') { $pairs[] = $k . '=' . $this->encode($v); } }
    return $uri . (strpos($uri, '?') !== false ? '&' : '?') . implode('&', $pairs);
  }
  // https anywhere, http only on this machine (native and CLI clients); custom schemes are a later decision. Never a
  // fragment (RFC 6749 3.1.2): the code would be added after it, where the app's server never sees it
  private function redirectAllowed($u) {
    return is_string($u) && strlen($u) <= self::URI_MAX && !preg_match('/[\s#]/', $u) && (preg_match('#^https://[^\s/?\#]+#i', $u) || preg_match('#^http://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?(/|$)#iD', $u));
  }

  /** Every active plugin that implements oauth.resource, with what it describes (unconfigured ones are left out). */
  private function resources($ctx) {
    $out = [];
    foreach ($ctx->plugins->list() as $p) {
      if (!in_array('oauth.resource', $p['implements'] ?? [], true)) { continue; }
      $r = $ctx->contracts->call('oauth.resource', 'describe', (object) [], ['plugin' => $p['id']]);
      if (is_array($r) && empty($r['error']) && !empty($r['resource'])) {
        $out[] = ['plugin' => $p['id'], 'resource' => $r['resource'], 'title' => $r['title'] ?? $p['id'], 'scopes' => $r['scopes'] ?? []];
      }
    }
    return $out;
  }
  private function findResource($ctx, $uri) {
    foreach ($this->resources($ctx) as $r) { if ($r['resource'] === $uri) { return $r; } }
    return null;
  }

  /** The scopes to grant: the ones asked for, all offered by the resource, or by default every read scope. */
  private function pickScopes($resource, $requested) {
    $offered = array_map(function ($s) { return $s['scope']; }, $resource['scopes']);
    $asked = $this->words($requested);
    foreach ($asked as $s) { if (!in_array($s, $offered, true)) { return null; } }
    if ($asked) { return $asked; }
    $reads = [];
    foreach ($resource['scopes'] as $s) { if (empty($s['write'])) { $reads[] = $s['scope']; } }
    return $reads;
  }
  private function scopeList($resource) { return implode(' ', array_map(function ($s) { return $s['scope']; }, $resource['scopes'])); }

  /** Validate an authorization request (RFC 6749 4.1.1 + PKCE + RFC 8707); returns an error response or what consent shows. */
  private function checkRequest($ctx, $q) {
    if (($q['response_type'] ?? null) !== 'code') { return $this->fail(400, 'unsupported_response_type', 'only response_type=code is supported'); }
    $client = null;
    foreach ($this->read($ctx, 'clients') as $c) { if ($c['client_id'] === ($q['client_id'] ?? null)) { $client = $c; } }
    if (!$client) { return $this->fail(400, 'invalid_client', 'unknown client_id'); }
    if (!in_array($q['redirect_uri'] ?? null, $client['redirect_uris'], true)) { return $this->fail(400, 'invalid_request', 'redirect_uri is not registered for this client'); }
    if (($q['code_challenge_method'] ?? null) !== 'S256' || empty($q['code_challenge'])) { return $this->fail(400, 'invalid_request', 'PKCE with code_challenge_method=S256 is required'); }
    $resource = $this->findResource($ctx, $q['resource'] ?? null);
    if (!$resource) { return $this->fail(400, 'invalid_target', 'resource is not something this server issues tokens for'); }
    $scopes = $this->pickScopes($resource, $q['scope'] ?? null);
    if ($scopes === null) { return $this->fail(400, 'invalid_scope', 'scope must be from: ' . $this->scopeList($resource)); }
    return ['client' => $client, 'resource' => $resource, 'scopes' => $scopes];
  }

  private function issueTokens($ctx, $grant) {
    $access = $this->rand('hax_at_');
    $refresh = $this->rand('hax_rt_');
    $minutes = (int) ($ctx->settings['accessTokenMinutes'] ?? 0) ?: 60;
    $days = (int) ($ctx->settings['refreshTokenDays'] ?? 0) ?: 30;
    // tokens past their time are dropped here, so the file does not grow for ever; a used refresh token stays until
    // then, so using it again is still noticed
    $now = $ctx->now();
    $rows = [
      ['id' => $this->newId('tok-'), 'hash' => $this->hash($access), 'kind' => 'access', 'grant' => $grant['id'], 'expires' => $now + $minutes * 60000, 'revoked' => false],
      ['id' => $this->newId('tok-'), 'hash' => $this->hash($refresh), 'kind' => 'refresh', 'grant' => $grant['id'], 'expires' => $now + $days * self::DAY, 'revoked' => false],
    ];
    $this->change($ctx, 'tokens', function ($tokens) use ($rows, $now) {
      $tokens = array_values(array_filter($tokens, fn($t) => empty($t['expires']) || $t['expires'] > $now));
      return array_merge($tokens, $rows);
    });
    return ['status' => 200, 'headers' => ['cache-control' => 'no-store'], 'body' => ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => $minutes * 60, 'refresh_token' => $refresh, 'scope' => implode(' ', $grant['scopes'])]];
  }

  /** Revoke a grant and every token issued under it. */
  private function revokeGrant($ctx, $grantId) {
    $this->change($ctx, 'grants', function ($grants) use ($grantId) {
      foreach ($grants as $i => $g) { if ($g['id'] === $grantId) { $grants[$i]['revoked'] = true; } }
      return $grants;
    });
    $this->change($ctx, 'tokens', function ($tokens) use ($grantId) {
      foreach ($tokens as $i => $t) { if ($t['grant'] === $grantId) { $tokens[$i]['revoked'] = true; } }
      return $tokens;
    });
  }
  private function liveGrant($ctx, $id) {
    foreach ($this->read($ctx, 'grants') as $g) { if ($g['id'] === $id && empty($g['revoked'])) { return $g; } }
    return null;
  }

  /**
   * Implements operation oauthScreen.
   *
   * The screen Configure opens: what the signed-in person approved, and fields to add an app or make a token.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  query: the values typed so far (name, redirect, resource, access).
   * @return array  a screen document (schema/admin-screen.schema.json).
   */
  public function oauthScreen($ctx, $req) {
    $q = $req['query'] ?? [];
    $text = function ($k) use ($q) { return is_scalar($q[$k] ?? null) ? (string) $q[$k] : ''; };
    $offered = $this->resources($ctx);
    $values = ['name' => $text('name'), 'redirect' => $text('redirect'), 'resource' => $text('resource') !== '' ? $text('resource') : (count($offered) === 1 ? $offered[0]['resource'] : ''), 'access' => $text('access') === 'write' ? 'write' : 'read'];
    $options = ['' => 'Choose one'];
    foreach ($offered as $r) { $options[$r['resource']] = "{$r['title']} ({$r['resource']})"; }
    $approved = array_map(function ($g) {
      return ['id' => $g['id'], 'name' => $g['client_name'], 'resource' => $g['resource'], 'access' => implode(', ', $g['scopes']), 'created' => gmdate('Y-m-d\TH:i:s', intdiv((int) $g['created'], 1000)) . sprintf('.%03dZ', (int) $g['created'] % 1000)];
    }, $this->oauthGrantList($ctx, [])['items']);
    $apps = array_map(function ($c) { return ['name' => $c['client_name'], 'client' => $c['client_id'], 'redirect' => implode(' ', $c['redirect_uris'])]; }, $this->read($ctx, 'clients'));
    return [
      'title' => 'Approved apps',
      'description' => 'Apps and scripts that can use this site as you.',
      'query' => $values,
      'blocks' => array_merge($offered ? [] : [['type' => 'notice', 'level' => 'warning', 'text' => 'Nothing accepts these tokens yet. Turn on a plugin that does, such as MCP access.']], [
        ['type' => 'table', 'caption' => 'What you approved', 'columns' => [['key' => 'name', 'label' => 'App'], ['key' => 'resource', 'label' => 'For'], ['key' => 'access', 'label' => 'Can'], ['key' => 'created', 'label' => 'Approved', 'kind' => 'time']], 'rows' => $approved, 'rowKey' => 'id', 'select' => true, 'empty' => 'You have not approved anything.'],
        ['type' => 'actions', 'items' => [['id' => 'revoke', 'label' => 'Take back', 'icon' => 'icons:block', 'variant' => 'danger', 'operation' => 'oauthScreenRevoke', 'selection' => 'required', 'confirm' => 'Stop the checked apps from using this site as you?']]],
        ['type' => 'filters', 'fields' => [
          ['property' => 'name', 'title' => 'Name', 'description' => 'Of the app or script', 'inputMethod' => 'textfield'],
          ['property' => 'redirect', 'title' => 'Return address', 'description' => 'Only for an app: where it asks people to be sent back to', 'inputMethod' => 'textfield'],
          ['property' => 'resource', 'title' => 'Token for', 'description' => 'Only for a token', 'inputMethod' => 'select', 'options' => $options],
          ['property' => 'access', 'title' => 'Token can', 'description' => 'Only for a token', 'inputMethod' => 'select', 'options' => ['read' => 'Read', 'write' => 'Read and change']],
        ], 'values' => $values],
        ['type' => 'actions', 'items' => [
          ['id' => 'token', 'label' => 'Make a token', 'icon' => 'icons:vpn-key', 'operation' => 'oauthScreenToken', 'filters' => true],
          ['id' => 'app', 'label' => 'Add an app', 'icon' => 'icons:add', 'operation' => 'oauthScreenApp', 'filters' => true],
        ]],
        ['type' => 'table', 'caption' => 'Apps that can ask', 'columns' => [['key' => 'name', 'label' => 'App'], ['key' => 'client', 'label' => 'Client ID', 'kind' => 'code'], ['key' => 'redirect', 'label' => 'Return address', 'kind' => 'code']], 'rows' => $apps, 'empty' => 'No apps yet.'],
      ]),
    ];
  }

  /**
   * Implements operation oauthScreenRevoke.
   *
   * Takes back the approvals the signed-in person checked; only ever their own.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  body ids: grant ids.
   * @return array  { message }.
   */
  public function oauthScreenRevoke($ctx, $req) {
    $n = 0;
    foreach (is_array($req['body']['ids'] ?? null) ? $req['body']['ids'] : [] as $id) {
      $r = $this->oauthGrantRevoke($ctx, ['params' => ['id' => (string) $id]]);
      if (isset($r['revoked'])) { $n++; }
    }
    return ['message' => "Took back $n"];
  }

  /**
   * Implements operation oauthScreenToken.
   *
   * Makes a personal token from the screen's fields. The answer is the only time it is shown.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  body filters { name, resource, access }.
   * @return array  { message } with the token, or a 422 response.
   */
  public function oauthScreenToken($ctx, $req) {
    $f = is_array($req['body']['filters'] ?? null) ? $req['body']['filters'] : [];
    $write = ($f['access'] ?? null) === 'write';
    $r = $this->findResource($ctx, $f['resource'] ?? null);
    if (!$r) { return ['status' => 422, 'body' => ['error' => 'Choose what the token is for']]; }
    if ($write && !array_filter($r['scopes'], function ($s) { return !empty($s['write']); })) { return ['status' => 422, 'body' => ['error' => "{$r['title']} only allows reading right now"]]; }
    $scopes = array_filter($r['scopes'], function ($s) use ($write) { return empty($s['write']) || $write; });
    $made = $this->oauthPersonalTokenCreate($ctx, ['body' => ['resource' => $r['resource'], 'scope' => implode(' ', array_column($scopes, 'scope')), 'label' => is_scalar($f['name'] ?? null) ? (string) $f['name'] : '']]);
    return isset($made['status']) ? $made : ['message' => "Copy this token now. It is not shown again: {$made['token']}"];
  }

  /**
   * Implements operation oauthScreenApp.
   *
   * Adds an app from the screen's fields, so it can ask people for approval without registering itself.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  body filters { name, redirect }.
   * @return array  { message } with the client id, or a 422 response.
   */
  public function oauthScreenApp($ctx, $req) {
    $f = is_array($req['body']['filters'] ?? null) ? $req['body']['filters'] : [];
    $name = mb_substr($this->clean($f['name'] ?? ''), 0, self::NAME_MAX, 'UTF-8');
    $redirect = trim(is_scalar($f['redirect'] ?? null) ? (string) $f['redirect'] : '');
    if ($name === '') { return ['status' => 422, 'body' => ['error' => 'Name the app']]; }
    if (!$this->redirectAllowed($redirect)) { return ['status' => 422, 'body' => ['error' => 'The return address must start with https://, or http://localhost']]; }
    $client = ['client_id' => 'hax_client_' . bin2hex(random_bytes(8)), 'client_name' => $name, 'redirect_uris' => [$redirect], 'registered' => 'admin', 'created' => $ctx->now()];
    $this->change($ctx, 'clients', function ($clients) use ($client) { $clients[] = $client; return $clients; });
    return ['message' => "Added. Its client ID is {$client['client_id']}"];
  }

  /**
   * Implements operation oauthMetadata.
   *
   * Publishes the authorization server metadata (RFC 8414) MCP clients read first; core also serves it at /.well-known/oauth-authorization-server.
   *
   * @param object $ctx  Platform context (spec/13); settings.issuer, dynamicRegistration.
   * @param array  $req  Unused.
   * @return array  the metadata document.
   */
  public function oauthMetadata($ctx, $req) {
    $issuer = $this->issuerOf($ctx);
    $api = $issuer . '/system/api/v1/plugins/oauth';
    $scopes = [];
    foreach ($this->resources($ctx) as $r) { foreach ($r['scopes'] as $s) { if (!in_array($s['scope'], $scopes, true)) { $scopes[] = $s['scope']; } } }
    return [
      'issuer' => $issuer,
      'authorization_endpoint' => $api . '/page/oauth-approve',
      'token_endpoint' => $api . '/token',
      'revocation_endpoint' => $api . '/revoke',
      'response_types_supported' => ['code'],
      'grant_types_supported' => ['authorization_code', 'refresh_token'],
      'code_challenge_methods_supported' => ['S256'],
      'token_endpoint_auth_methods_supported' => ['none'],
      'scopes_supported' => $scopes,
    // left out while apps cannot register themselves: a client reads its presence as "yes"
    ] + (($ctx->settings['dynamicRegistration'] ?? false) === true ? ['registration_endpoint' => $api . '/register'] : []);
  }

  /**
   * Implements operation oauthAuthorizeCheck.
   *
   * Validates an authorization request and describes it for the consent screen: which app, which resource, which scopes.
   *
   * @param object $ctx  Platform context (spec/13); user is the person signed in to the dashboard.
   * @param array  $req  query: the authorization request parameters.
   * @return array  [client, resource, scopes], or a 400 [error, error_description].
   */
  public function oauthAuthorizeCheck($ctx, $req) {
    $q = $req['query'] ?? [];
    $r = $this->checkRequest($ctx, $q);
    if (isset($r['status'])) { return $r; }
    $scopes = [];
    foreach ($r['resource']['scopes'] as $s) { if (in_array($s['scope'], $r['scopes'], true)) { $scopes[] = $s; } }
    return [
      'client' => ['client_id' => $r['client']['client_id'], 'client_name' => $r['client']['client_name'], 'redirect_uri' => $q['redirect_uri']],
      'resource' => ['resource' => $r['resource']['resource'], 'title' => $r['resource']['title']],
      'scopes' => $scopes,
    ];
  }

  /**
   * Implements operation oauthAuthorizeDecide.
   *
   * Records the person's answer: on approval it stores a grant and a single-use code bound to the PKCE challenge, then returns the redirect back to the app.
   *
   * @param object $ctx  Platform context (spec/13); user approves for themselves only.
   * @param array  $req  body: the same parameters as the check, plus approve and an optional site.
   * @return array  [redirect], or a 400 [error, error_description].
   */
  public function oauthAuthorizeDecide($ctx, $req) {
    $b = $req['body'] ?? [];
    $r = $this->checkRequest($ctx, $b);
    if (isset($r['status'])) { return $r; }
    if (($b['approve'] ?? null) !== true) { return ['redirect' => $this->redirectWith($b['redirect_uri'], ['error' => 'access_denied', 'state' => $b['state'] ?? null])]; }
    $now = $ctx->now();
    $grant = ['id' => $this->newId('grant-'), 'user' => $this->userId($ctx), 'client_id' => $r['client']['client_id'], 'client_name' => $r['client']['client_name'], 'resource' => $r['resource']['resource'], 'resourcePlugin' => $r['resource']['plugin'], 'scopes' => $r['scopes'], 'site' => $b['site'] ?? null, 'created' => $now, 'revoked' => false];
    $this->change($ctx, 'grants', function ($grants) use ($grant) { $grants[] = $grant; return $grants; });
    $code = $this->rand('hax_ac_');
    $row = ['hash' => $this->hash($code), 'grant' => $grant['id'], 'client_id' => $grant['client_id'], 'redirect_uri' => $b['redirect_uri'], 'challenge' => $b['code_challenge'], 'expires' => $now + 60000];
    $this->change($ctx, 'codes', function ($codes) use ($row, $now) {
      $codes = array_values(array_filter($codes, fn($c) => $c['expires'] > $now));
      $codes[] = $row;
      return $codes;
    });
    return ['redirect' => $this->redirectWith($b['redirect_uri'], ['code' => $code, 'state' => $b['state'] ?? null])];
  }

  /**
   * Implements operation oauthToken.
   *
   * Exchanges a code and its PKCE verifier, or a refresh token, for an access token and a new refresh token; a refresh token used twice revokes its whole grant.
   *
   * @param object $ctx  Platform context (spec/13); settings.accessTokenMinutes, refreshTokenDays.
   * @param array  $req  body: grant_type and its parameters.
   * @return array  [access_token, token_type, expires_in, refresh_token, scope], or a 400 [error, error_description].
   */
  public function oauthToken($ctx, $req) {
    $b = $req['body'] ?? [];
    $type = $b['grant_type'] ?? null;
    if ($type === 'authorization_code') {
      $now = $ctx->now();
      $c = null;
      // single use, even when the rest fails: the code is taken out in the step that finds it
      $this->change($ctx, 'codes', function ($codes) use ($b, $now, &$c) {
        $found = null;
        foreach ($codes as $i => $x) { if ($x['hash'] === $this->hash($b['code'] ?? '')) { $found = $i; break; } }
        if ($found === null || $codes[$found]['expires'] < $now) { return $codes; }
        $c = $codes[$found];
        array_splice($codes, $found, 1);
        return $codes;
      });
      if ($c === null) { return $this->fail(400, 'invalid_grant', 'unknown or expired code'); }
      if ($c['client_id'] !== ($b['client_id'] ?? null) || $c['redirect_uri'] !== ($b['redirect_uri'] ?? null)) { return $this->fail(400, 'invalid_grant', 'client_id or redirect_uri does not match the code'); }
      if ($this->s256($b['code_verifier'] ?? '') !== $c['challenge']) { return $this->fail(400, 'invalid_grant', 'code_verifier does not match the code_challenge'); }
      $grant = $this->liveGrant($ctx, $c['grant']);
      if (!$grant) { return $this->fail(400, 'invalid_grant', 'the approval was revoked'); }
      if (!empty($b['resource']) && $b['resource'] !== $grant['resource']) { return $this->fail(400, 'invalid_target', 'resource does not match the approval'); }
      return $this->issueTokens($ctx, $grant);
    }
    if ($type === 'refresh_token') {
      $now = $ctx->now();
      $grants = $this->read($ctx, 'grants');
      $answer = $this->fail(400, 'invalid_grant', 'unknown refresh token');
      $reused = null;
      $grant = null;
      // the token is marked used in the step that finds it unused, so of two requests with one token only one is served
      $this->change($ctx, 'tokens', function ($tokens) use ($b, $now, $grants, &$answer, &$reused, &$grant) {
        $found = null;
        foreach ($tokens as $i => $t) { if ($t['kind'] === 'refresh' && $t['hash'] === $this->hash($b['refresh_token'] ?? '')) { $found = $i; } }
        if ($found === null) { return $tokens; }
        $t = $tokens[$found];
        if (!empty($t['revoked'])) { $reused = $t['grant']; return $tokens; }
        $g = null;
        foreach ($grants as $x) { if ($x['id'] === $t['grant'] && empty($x['revoked'])) { $g = $x; } }
        if (!$g || $t['expires'] < $now) { $answer = $this->fail(400, 'invalid_grant', 'expired or revoked'); return $tokens; }
        if (!empty($b['client_id']) && $b['client_id'] !== $g['client_id']) { $answer = $this->fail(400, 'invalid_grant', 'client_id does not match'); return $tokens; }
        $grant = $g;
        $tokens[$found]['revoked'] = true;
        return $tokens;
      });
      if ($reused !== null) {
        $this->revokeGrant($ctx, $reused); // reuse of a rotated refresh token: assume it leaked
        return $this->fail(400, 'invalid_grant', 'refresh token already used; the approval has been revoked');
      }
      if (!$grant) { return $answer; }
      return $this->issueTokens($ctx, $grant);
    }
    return $this->fail(400, 'unsupported_grant_type', 'grant_type must be authorization_code or refresh_token');
  }

  /**
   * Implements operation oauthRegister.
   *
   * Registers a public client (no secret) when dynamic registration is turned on; redirect URIs must be https, or http on this machine.
   *
   * @param object $ctx  Platform context (spec/13); settings.dynamicRegistration.
   * @param array  $req  body: [client_name, redirect_uris].
   * @return array  201 with the client, 400, or 403 when registration is off.
   */
  public function oauthRegister($ctx, $req) {
    if (($ctx->settings['dynamicRegistration'] ?? false) !== true) { return $this->fail(403, 'access_denied', 'dynamic client registration is turned off on this server'); }
    $b = $req['body'] ?? [];
    $uris = is_array($b['redirect_uris'] ?? null) ? array_values($b['redirect_uris']) : [];
    $ok = count($uris) > 0 && count($uris) <= self::URIS_MAX;
    foreach ($uris as $u) { if (!$this->redirectAllowed($u)) { $ok = false; } }
    if (!$ok) { return $this->fail(400, 'invalid_redirect_uri', 'redirect_uris must be 1 to ' . self::URIS_MAX . ' addresses that are https, or http on localhost, with no fragment'); }
    $now = $ctx->now();
    $client = ['client_id' => 'hax_client_' . bin2hex(random_bytes(8)), 'client_name' => mb_substr($this->clean($b['client_name'] ?? ''), 0, self::NAME_MAX, 'UTF-8') ?: 'Unnamed app', 'redirect_uris' => $uris, 'registered' => 'dynamic', 'created' => $now];
    // Security (registration): anyone may call this, so the list is bounded. A self-registered app nobody approved
    // within a day makes room first; with no room left the answer is 429 and nothing is stored
    $approved = [];
    foreach ($this->read($ctx, 'grants') as $g) { if (empty($g['revoked'])) { $approved[$g['client_id']] = true; } }
    $full = false;
    $this->change($ctx, 'clients', function ($clients) use ($client, $approved, $now, &$full) {
      $dynamic = fn($list) => count(array_filter($list, fn($c) => ($c['registered'] ?? null) === 'dynamic'));
      if ($dynamic($clients) < self::DYNAMIC_MAX) { $clients[] = $client; return $clients; }
      $kept = array_values(array_filter($clients, fn($c) => ($c['registered'] ?? null) !== 'dynamic' || isset($approved[$c['client_id']]) || $now - (int) ($c['created'] ?? 0) < self::DAY));
      if ($dynamic($kept) >= self::DYNAMIC_MAX) { $full = true; return $clients; }
      $kept[] = $client;
      return $kept;
    });
    if ($full) { return $this->fail(429, 'temporarily_unavailable', 'too many apps have registered; try again later'); }
    return ['status' => 201, 'body' => ['client_id' => $client['client_id'], 'client_name' => $client['client_name'], 'redirect_uris' => $uris, 'token_endpoint_auth_method' => 'none', 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code']]];
  }

  /**
   * Implements operation oauthRevoke.
   *
   * Revokes a token; a refresh or personal token takes its whole grant with it. Always answers 200 so it reveals nothing about the token.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  body.token: the token to revoke.
   * @return object  an empty object (answered as {}).
   */
  public function oauthRevoke($ctx, $req) {
    $raw = $req['body']['token'] ?? '';
    $whole = null;
    $this->change($ctx, 'tokens', function ($tokens) use ($raw, &$whole) {
      foreach ($tokens as $i => $t) {
        if ($t['hash'] !== $this->hash($raw)) { continue; }
        if ($t['kind'] === 'access') { $tokens[$i]['revoked'] = true; } else { $whole = $t['grant']; }
        break;
      }
      return $tokens;
    });
    if ($whole !== null) { $this->revokeGrant($ctx, $whole); }
    return (object) [];
  }

  /**
   * Implements operation oauthGrantList.
   *
   * Lists the approvals the signed-in person has given and not revoked: which app, which resource, which scopes.
   *
   * @param object $ctx  Platform context (spec/13); user.
   * @param array  $req  Unused.
   * @return array  [items].
   */
  public function oauthGrantList($ctx, $req) {
    $me = $this->userId($ctx);
    $items = [];
    foreach ($this->read($ctx, 'grants') as $g) {
      if ($g['user'] === $me && empty($g['revoked'])) { $items[] = ['id' => $g['id'], 'client_id' => $g['client_id'], 'client_name' => $g['client_name'], 'resource' => $g['resource'], 'scopes' => $g['scopes'], 'site' => $g['site'], 'created' => $g['created']]; }
    }
    return ['items' => $items];
  }

  /**
   * Implements operation oauthGrantRevoke.
   *
   * Takes an app's access away: the grant and every token issued under it stop working at once.
   *
   * @param object $ctx  Platform context (spec/13); user may revoke only their own grants.
   * @param array  $req  params.id: the grant id.
   * @return array  [revoked => id], or 404.
   */
  public function oauthGrantRevoke($ctx, $req) {
    $me = $this->userId($ctx);
    foreach ($this->read($ctx, 'grants') as $g) {
      if ($g['id'] === ($req['params']['id'] ?? null) && $g['user'] === $me && empty($g['revoked'])) { $this->revokeGrant($ctx, $g['id']); return ['revoked' => $g['id']]; }
    }
    return ['status' => 404, 'body' => ['error' => 'not found']];
  }

  /**
   * Implements operation oauthPersonalTokenCreate.
   *
   * Issues a token for a headless client (stdio MCP, a script) without the browser flow, for one resource and its scopes; the raw token is returned once.
   *
   * @param object $ctx  Platform context (spec/13); user.
   * @param array  $req  body: [label, resource, scope, site, expiresInDays].
   * @return array  [id, token, scope, resource, expires], or a 400 [error, error_description].
   */
  public function oauthPersonalTokenCreate($ctx, $req) {
    $b = $req['body'] ?? [];
    $resource = $this->findResource($ctx, $b['resource'] ?? null);
    if (!$resource) { return $this->fail(400, 'invalid_target', 'resource is not something this server issues tokens for'); }
    $scopes = $this->pickScopes($resource, $b['scope'] ?? null);
    if ($scopes === null) { return $this->fail(400, 'invalid_scope', 'scope must be from: ' . $this->scopeList($resource)); }
    $days = $b['expiresInDays'] ?? null;
    if ($days !== null && !(is_int($days) && $days >= 1 && $days <= 365)) { return $this->fail(400, 'invalid_request', 'expiresInDays is a whole number from 1 to 365'); }
    $now = $ctx->now();
    $grant = ['id' => $this->newId('grant-'), 'user' => $this->userId($ctx), 'client_id' => 'personal', 'client_name' => mb_substr($this->clean($b['label'] ?? ''), 0, self::NAME_MAX, 'UTF-8') ?: 'Personal token', 'resource' => $resource['resource'], 'resourcePlugin' => $resource['plugin'], 'scopes' => $scopes, 'site' => $b['site'] ?? null, 'created' => $now, 'revoked' => false];
    $this->change($ctx, 'grants', function ($grants) use ($grant) { $grants[] = $grant; return $grants; });
    $token = $this->rand('hax_pt_');
    $expires = $days === null ? null : $now + $days * self::DAY;
    $row = ['id' => $this->newId('tok-'), 'hash' => $this->hash($token), 'kind' => 'personal', 'grant' => $grant['id'], 'expires' => $expires, 'revoked' => false];
    $this->change($ctx, 'tokens', function ($tokens) use ($row) { $tokens[] = $row; return $tokens; });
    return ['id' => $grant['id'], 'token' => $token, 'scope' => implode(' ', $scopes), 'resource' => $resource['resource'], 'expires' => $expires];
  }

  /**
   * Implements operation oauthResourceList.
   *
   * Lists what tokens can be issued for (every configured oauth.resource implementer) and the scopes each accepts.
   *
   * @param object $ctx  Platform context (spec/13).
   * @param array  $req  Unused.
   * @return array  [items].
   */
  public function oauthResourceList($ctx, $req) {
    return ['items' => $this->resources($ctx)];
  }

  /**
   * Implements hook rest.before.request.
   *
   * Drops any x-hax-oauth-grant header a client sent; for a request carrying one of this plugin's tokens, refuses it unless the token is live and the resource it was issued for allows the call, then passes the grant on in that header.
   *
   * @param object $ctx  subject: the incoming request [method, path, operationId, plugin, headers].
   * @return mixed  the request with the grant header set or removed, or a veto (401 bad token, 403 not allowed).
   */
  public function restBeforeRequest($ctx) {
    $s = $ctx->subject;
    $headers = $s['headers'] ?? [];
    unset($headers[self::GRANT_HEADER]);
    $s['headers'] = $headers;
    if (!preg_match('/^Bearer\s+(hax_(?:at|pt)_[0-9a-f]+)$/i', (string) ($headers['authorization'] ?? ''), $m)) { return $s; }
    $grant = null;
    foreach ($this->read($ctx, 'tokens') as $t) {
      if (($t['kind'] === 'access' || $t['kind'] === 'personal') && $t['hash'] === $this->hash($m[1])) {
        if (empty($t['revoked']) && (empty($t['expires']) || $t['expires'] > $ctx->now())) { $grant = $this->liveGrant($ctx, $t['grant']); }
        break;
      }
    }
    if (!$grant) { return $ctx->veto('invalid, expired or revoked token', 401); }
    $verdict = $ctx->contracts->call('oauth.resource', 'check', ['grant' => $this->pub($grant), 'request' => ['operationId' => $s['operationId'] ?? null, 'method' => $s['method'] ?? null, 'path' => $s['path'] ?? null, 'plugin' => $s['plugin'] ?? null, 'site' => $s['site'] ?? null]], ['plugin' => $grant['resourcePlugin']]);
    if (!is_array($verdict) || ($verdict['allow'] ?? null) !== true) { return $ctx->veto((is_array($verdict) && !empty($verdict['message'])) ? $verdict['message'] : 'this token may not call ' . ($s['operationId'] ?? ''), 403); }
    $s['headers'][self::GRANT_HEADER] = json_encode($this->pub($grant), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    // core takes the request from here as this person (spec/06, rest.before.request)
    $s['user'] = ['id' => $grant['user']];
    return $s;
  }
}
