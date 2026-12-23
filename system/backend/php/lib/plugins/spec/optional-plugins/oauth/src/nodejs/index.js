// OAuth 2.1 authorization server (Node). Mirrored in src/php/Plugin.php.
// Tokens are opaque random strings; only their SHA-256 is stored. Prefixes say what a string is:
// hax_ac_ authorization code, hax_at_ access token, hax_rt_ refresh token, hax_pt_ personal token.
import { createHash, randomBytes } from "node:crypto";

const GRANT_HEADER = "x-hax-oauth-grant";
const hash = (t) => createHash("sha256").update(String(t)).digest("hex");
const s256 = (v) => createHash("sha256").update(String(v)).digest("base64").replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
const rand = (prefix) => `${prefix}${randomBytes(24).toString("hex")}`;
const fail = (status, error, description) => ({ status, body: { error, error_description: description } });
const read = async (ctx, id) => (await ctx.storage.read(id)) || [];
// Security (tokens): a store is read, changed and written as one step (spec/04, storage.update), so two requests at once
// can neither both spend one code or one refresh token, nor write back a list from before a revocation
const change = (ctx, id, fn) => ctx.storage.update(id, (stored) => fn(Array.isArray(stored) ? stored : []));
const newId = (prefix) => `${prefix}${randomBytes(8).toString("hex")}`;
// what a client that registers itself may store, and how many of them are kept (RFC 7591 registration is anonymous)
const NAME_MAX = 100;
const URI_MAX = 2000;
const URIS_MAX = 5;
const DYNAMIC_MAX = 200;
const DAY = 86400000;
const clean = (v) => String(v ?? "").replace(/[\u0000-\u001f\u007f]/g, " ").replace(/ +/g, " ").trim();
const words = (s) => String(s || "").split(/\s+/).filter(Boolean);
const issuerOf = (ctx) => String(ctx.settings.issuer || "").replace(/\/+$/, "");
// what a resource and the grant header may see of a grant (never hashes, never other people's data)
const pub = (g) => ({ id: g.id, user: g.user, client_id: g.client_id, resource: g.resource, scopes: g.scopes, site: g.site });
const redirectWith = (uri, params) => uri + (uri.includes("?") ? "&" : "?") + Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== "").map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join("&");
// https anywhere, http only on this machine (native and CLI clients); custom schemes are a later decision. Never a
// fragment (RFC 6749 3.1.2): the code would be added after it, where the app's server never sees it
const redirectAllowed = (u) => typeof u === "string" && u.length <= URI_MAX && !/[\s#]/.test(u) && (/^https:\/\/[^\s/?#]+/i.test(u) || /^http:\/\/(localhost|127\.0\.0\.1|\[::1\])(:\d+)?(\/|$)/i.test(u));

/** Every active plugin that implements oauth.resource, with what it describes (unconfigured ones are left out). */
async function resources(ctx) {
  const out = [];
  for (const p of await ctx.plugins.list()) {
    if (!(p.implements || []).includes("oauth.resource")) continue;
    const r = await ctx.contracts.call("oauth.resource", "describe", {}, { plugin: p.id });
    if (r && !r.error && r.resource) out.push({ plugin: p.id, resource: r.resource, title: r.title || p.id, scopes: r.scopes || [] });
  }
  return out;
}

/** The scopes to grant: the ones asked for, all offered by the resource, or by default every read scope. */
function pickScopes(resource, requested) {
  const offered = resource.scopes.map((s) => s.scope);
  const asked = words(requested);
  if (asked.some((s) => !offered.includes(s))) return null;
  return asked.length ? asked : resource.scopes.filter((s) => !s.write).map((s) => s.scope);
}

/** Validate an authorization request (RFC 6749 4.1.1 + PKCE + RFC 8707); returns { error } or what consent shows. */
async function checkRequest(ctx, q) {
  if (q.response_type !== "code") return fail(400, "unsupported_response_type", "only response_type=code is supported");
  const client = (await read(ctx, "clients")).find((c) => c.client_id === q.client_id);
  if (!client) return fail(400, "invalid_client", "unknown client_id");
  if (!client.redirect_uris.includes(q.redirect_uri)) return fail(400, "invalid_request", "redirect_uri is not registered for this client");
  if (q.code_challenge_method !== "S256" || !q.code_challenge) return fail(400, "invalid_request", "PKCE with code_challenge_method=S256 is required");
  const resource = (await resources(ctx)).find((r) => r.resource === q.resource);
  if (!resource) return fail(400, "invalid_target", "resource is not something this server issues tokens for");
  const scopes = pickScopes(resource, q.scope);
  if (!scopes) return fail(400, "invalid_scope", `scope must be from: ${resource.scopes.map((s) => s.scope).join(" ")}`);
  return { client, resource, scopes };
}

async function issueTokens(ctx, grant) {
  const access = rand("hax_at_");
  const refresh = rand("hax_rt_");
  const minutes = Number(ctx.settings.accessTokenMinutes) || 60;
  const days = Number(ctx.settings.refreshTokenDays) || 30;
  // tokens past their time are dropped here, so the file does not grow for ever; a used refresh token stays until then,
  // so using it again is still noticed
  const now = ctx.now();
  await change(ctx, "tokens", (tokens) => [
    ...tokens.filter((t) => !t.expires || t.expires > now),
    { id: newId("tok-"), hash: hash(access), kind: "access", grant: grant.id, expires: now + minutes * 60000, revoked: false },
    { id: newId("tok-"), hash: hash(refresh), kind: "refresh", grant: grant.id, expires: now + days * DAY, revoked: false },
  ]);
  return { status: 200, headers: { "cache-control": "no-store" }, body: { access_token: access, token_type: "Bearer", expires_in: minutes * 60, refresh_token: refresh, scope: grant.scopes.join(" ") } };
}

/** Revoke a grant and every token issued under it. */
async function revokeGrant(ctx, grantId) {
  await change(ctx, "grants", (grants) => grants.map((g) => (g.id === grantId ? { ...g, revoked: true } : g)));
  await change(ctx, "tokens", (tokens) => tokens.map((t) => (t.grant === grantId ? { ...t, revoked: true } : t)));
}

const plugin = {
  operations: {
    /**
     * Implements operation oauthScreen.
     *
     * The screen Configure opens: what the signed-in person approved, and fields to add an app or make a token.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @param {object} req  req.query: the values typed so far (name, redirect, resource, access).
     * @returns {Promise<object>}  a screen document (schema/admin-screen.schema.json).
     */
    async oauthScreen(ctx, req) {
      const q = req.query || {};
      const offered = await resources(ctx);
      const clients = await read(ctx, "clients");
      const { items } = await plugin.operations.oauthGrantList(ctx);
      const values = { name: String(q.name || ""), redirect: String(q.redirect || ""), resource: String(q.resource || (offered.length === 1 ? offered[0].resource : "")), access: q.access === "write" ? "write" : "read" };
      return {
        title: "Approved apps",
        description: "Apps and scripts that can use this site as you.",
        query: values,
        blocks: [
          ...(offered.length ? [] : [{ type: "notice", level: "warning", text: "Nothing accepts these tokens yet. Turn on a plugin that does, such as MCP access." }]),
          { type: "table", caption: "What you approved", columns: [{ key: "name", label: "App" }, { key: "resource", label: "For" }, { key: "access", label: "Can" }, { key: "created", label: "Approved", kind: "time" }], rows: items.map((g) => ({ id: g.id, name: g.client_name, resource: g.resource, access: g.scopes.join(", "), created: new Date(g.created).toISOString() })), rowKey: "id", select: true, empty: "You have not approved anything." },
          { type: "actions", items: [{ id: "revoke", label: "Take back", icon: "icons:block", variant: "danger", operation: "oauthScreenRevoke", selection: "required", confirm: "Stop the checked apps from using this site as you?" }] },
          { type: "filters", fields: [
            { property: "name", title: "Name", description: "Of the app or script", inputMethod: "textfield" },
            { property: "redirect", title: "Return address", description: "Only for an app: where it asks people to be sent back to", inputMethod: "textfield" },
            { property: "resource", title: "Token for", description: "Only for a token", inputMethod: "select", options: Object.fromEntries([["", "Choose one"], ...offered.map((r) => [r.resource, `${r.title} (${r.resource})`])]) },
            { property: "access", title: "Token can", description: "Only for a token", inputMethod: "select", options: { read: "Read", write: "Read and change" } },
          ], values },
          { type: "actions", items: [
            { id: "token", label: "Make a token", icon: "icons:vpn-key", operation: "oauthScreenToken", filters: true },
            { id: "app", label: "Add an app", icon: "icons:add", operation: "oauthScreenApp", filters: true },
          ] },
          { type: "table", caption: "Apps that can ask", columns: [{ key: "name", label: "App" }, { key: "client", label: "Client ID", kind: "code" }, { key: "redirect", label: "Return address", kind: "code" }], rows: clients.map((c) => ({ name: c.client_name, client: c.client_id, redirect: c.redirect_uris.join(" ") })), empty: "No apps yet." },
        ],
      };
    },
    /**
     * Implements operation oauthScreenRevoke.
     *
     * Takes back the approvals the signed-in person checked; only ever their own.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @param {object} req  req.body.ids: grant ids.
     * @returns {Promise<object>}  { message }.
     */
    async oauthScreenRevoke(ctx, req) {
      let n = 0;
      for (const id of (Array.isArray((req.body || {}).ids) ? req.body.ids : []).map(String)) {
        const r = await plugin.operations.oauthGrantRevoke(ctx, { params: { id } });
        if (r.revoked) n++;
      }
      return { message: `Took back ${n}` };
    },
    /**
     * Implements operation oauthScreenToken.
     *
     * Makes a personal token from the screen's fields. The answer is the only time it is shown.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @param {object} req  req.body.filters { name, resource, access }.
     * @returns {Promise<object>}  { message } with the token, or a 422 response.
     */
    async oauthScreenToken(ctx, req) {
      const f = (req.body || {}).filters || {};
      const r = (await resources(ctx)).find((x) => x.resource === f.resource);
      if (!r) return { status: 422, body: { error: "Choose what the token is for" } };
      if (f.access === "write" && !r.scopes.some((s) => s.write)) return { status: 422, body: { error: `${r.title} only allows reading right now` } };
      const scope = r.scopes.filter((s) => !s.write || f.access === "write").map((s) => s.scope).join(" ");
      const made = await plugin.operations.oauthPersonalTokenCreate(ctx, { body: { resource: r.resource, scope, label: String(f.name || "") } });
      return made.status ? made : { message: `Copy this token now. It is not shown again: ${made.token}` };
    },
    /**
     * Implements operation oauthScreenApp.
     *
     * Adds an app from the screen's fields, so it can ask people for approval without registering itself.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @param {object} req  req.body.filters { name, redirect }.
     * @returns {Promise<object>}  { message } with the client id, or a 422 response.
     */
    async oauthScreenApp(ctx, req) {
      const f = (req.body || {}).filters || {};
      const name = clean(f.name).slice(0, NAME_MAX);
      const redirect = String(f.redirect || "").trim();
      if (!name) return { status: 422, body: { error: "Name the app" } };
      if (!redirectAllowed(redirect)) return { status: 422, body: { error: "The return address must start with https://, or http://localhost" } };
      const client = { client_id: `hax_client_${randomBytes(8).toString("hex")}`, client_name: name, redirect_uris: [redirect], registered: "admin", created: ctx.now() };
      await change(ctx, "clients", (clients) => [...clients, client]);
      return { message: `Added. Its client ID is ${client.client_id}` };
    },
    /**
     * Implements operation oauthMetadata.
     *
     * Publishes the authorization server metadata (RFC 8414) MCP clients read first; core also serves it at /.well-known/oauth-authorization-server.
     *
     * @param {object} ctx  Platform context (spec/13); ctx.settings.issuer, dynamicRegistration.
     * @returns {Promise<object>}  the metadata document.
     */
    async oauthMetadata(ctx) {
      const issuer = issuerOf(ctx);
      const api = `${issuer}/system/api/v1/plugins/oauth`;
      const scopes = [...new Set((await resources(ctx)).flatMap((r) => r.scopes.map((s) => s.scope)))];
      return {
        issuer,
        authorization_endpoint: `${api}/page/oauth-approve`,
        token_endpoint: `${api}/token`,
        revocation_endpoint: `${api}/revoke`,
        // left out while apps cannot register themselves: a client reads its presence as "yes"
        ...(ctx.settings.dynamicRegistration === true ? { registration_endpoint: `${api}/register` } : {}),
        response_types_supported: ["code"],
        grant_types_supported: ["authorization_code", "refresh_token"],
        code_challenge_methods_supported: ["S256"],
        token_endpoint_auth_methods_supported: ["none"],
        scopes_supported: scopes,
      };
    },
    /**
     * Implements operation oauthAuthorizeCheck.
     *
     * Validates an authorization request and describes it for the consent screen: which app, which resource, which scopes.
     *
     * @param {object} ctx  Platform context (spec/13); ctx.user is the person signed in to the dashboard.
     * @param {object} req  req.query: the authorization request parameters.
     * @returns {Promise<object>}  { client, resource, scopes }, or a 400 { error, error_description }.
     */
    async oauthAuthorizeCheck(ctx, req) {
      const r = await checkRequest(ctx, req.query || {});
      if (r.status) return r;
      return {
        client: { client_id: r.client.client_id, client_name: r.client.client_name, redirect_uri: req.query.redirect_uri },
        resource: { resource: r.resource.resource, title: r.resource.title },
        scopes: r.resource.scopes.filter((s) => r.scopes.includes(s.scope)),
      };
    },
    /**
     * Implements operation oauthAuthorizeDecide.
     *
     * Records the person's answer: on approval it stores a grant and a single-use code bound to the PKCE challenge, then returns the redirect back to the app.
     *
     * @param {object} ctx  Platform context (spec/13); ctx.user approves for themselves only.
     * @param {object} req  req.body: the same parameters as the check, plus approve and an optional site.
     * @returns {Promise<object>}  { redirect }, or a 400 { error, error_description }.
     */
    async oauthAuthorizeDecide(ctx, req) {
      const b = req.body || {};
      const r = await checkRequest(ctx, b);
      if (r.status) return r;
      if (b.approve !== true) return { redirect: redirectWith(b.redirect_uri, { error: "access_denied", state: b.state }) };
      const now = ctx.now();
      const grant = { id: newId("grant-"), user: ctx.user ? ctx.user.id : null, client_id: r.client.client_id, client_name: r.client.client_name, resource: r.resource.resource, resourcePlugin: r.resource.plugin, scopes: r.scopes, site: b.site || null, created: now, revoked: false };
      await change(ctx, "grants", (grants) => [...grants, grant]);
      const code = rand("hax_ac_");
      await change(ctx, "codes", (codes) => [...codes.filter((c) => c.expires > now), { hash: hash(code), grant: grant.id, client_id: grant.client_id, redirect_uri: b.redirect_uri, challenge: b.code_challenge, expires: now + 60000 }]);
      return { redirect: redirectWith(b.redirect_uri, { code, state: b.state }) };
    },
    /**
     * Implements operation oauthToken.
     *
     * Exchanges a code and its PKCE verifier, or a refresh token, for an access token and a new refresh token; a refresh token used twice revokes its whole grant.
     *
     * @param {object} ctx  Platform context (spec/13); ctx.settings.accessTokenMinutes, refreshTokenDays.
     * @param {object} req  req.body: grant_type and its parameters.
     * @returns {Promise<object>}  { access_token, token_type, expires_in, refresh_token, scope }, or a 400 { error, error_description }.
     */
    async oauthToken(ctx, req) {
      const b = req.body || {};
      const grants = await read(ctx, "grants");
      if (b.grant_type === "authorization_code") {
        const now = ctx.now();
        let c = null;
        // single use, even when the rest fails: the code is taken out in the step that finds it
        await change(ctx, "codes", (codes) => {
          const found = codes.find((x) => x.hash === hash(b.code));
          if (!found || found.expires < now) return codes;
          c = found;
          return codes.filter((x) => x !== found);
        });
        if (!c) return fail(400, "invalid_grant", "unknown or expired code");
        if (c.client_id !== b.client_id || c.redirect_uri !== b.redirect_uri) return fail(400, "invalid_grant", "client_id or redirect_uri does not match the code");
        if (s256(b.code_verifier) !== c.challenge) return fail(400, "invalid_grant", "code_verifier does not match the code_challenge");
        const grant = grants.find((g) => g.id === c.grant && !g.revoked);
        if (!grant) return fail(400, "invalid_grant", "the approval was revoked");
        if (b.resource && b.resource !== grant.resource) return fail(400, "invalid_target", "resource does not match the approval");
        return issueTokens(ctx, grant);
      }
      if (b.grant_type === "refresh_token") {
        const now = ctx.now();
        let answer = fail(400, "invalid_grant", "unknown refresh token");
        let reused = null;
        let grant = null;
        // the token is marked used in the step that finds it unused, so of two requests with one token only one is served
        await change(ctx, "tokens", (tokens) => {
          const t = tokens.find((x) => x.kind === "refresh" && x.hash === hash(b.refresh_token));
          if (!t) return tokens;
          if (t.revoked) { reused = t.grant; return tokens; }
          const g = grants.find((x) => x.id === t.grant && !x.revoked);
          if (!g || t.expires < now) { answer = fail(400, "invalid_grant", "expired or revoked"); return tokens; }
          if (b.client_id && b.client_id !== g.client_id) { answer = fail(400, "invalid_grant", "client_id does not match"); return tokens; }
          grant = g;
          return tokens.map((x) => (x === t ? { ...x, revoked: true } : x));
        });
        if (reused) {
          await revokeGrant(ctx, reused); // reuse of a rotated refresh token: assume it leaked
          return fail(400, "invalid_grant", "refresh token already used; the approval has been revoked");
        }
        if (!grant) return answer;
        return issueTokens(ctx, grant);
      }
      return fail(400, "unsupported_grant_type", "grant_type must be authorization_code or refresh_token");
    },
    /**
     * Implements operation oauthRegister.
     *
     * Registers a public client (no secret) when dynamic registration is turned on; redirect URIs must be https, or http on this machine.
     *
     * @param {object} ctx  Platform context (spec/13); ctx.settings.dynamicRegistration.
     * @param {object} req  req.body: { client_name, redirect_uris }.
     * @returns {Promise<object>}  201 with the client, 400, or 403 when registration is off.
     */
    async oauthRegister(ctx, req) {
      if (ctx.settings.dynamicRegistration !== true) return fail(403, "access_denied", "dynamic client registration is turned off on this server");
      const b = req.body || {};
      const uris = Array.isArray(b.redirect_uris) ? b.redirect_uris : [];
      if (!uris.length || uris.length > URIS_MAX || !uris.every(redirectAllowed)) return fail(400, "invalid_redirect_uri", `redirect_uris must be 1 to ${URIS_MAX} addresses that are https, or http on localhost, with no fragment`);
      const now = ctx.now();
      const client = { client_id: `hax_client_${randomBytes(8).toString("hex")}`, client_name: clean(b.client_name).slice(0, NAME_MAX) || "Unnamed app", redirect_uris: uris, registered: "dynamic", created: now };
      // Security (registration): anyone may call this, so the list is bounded. A self-registered app nobody approved
      // within a day makes room first; with no room left the answer is 429 and nothing is stored
      const approved = new Set((await read(ctx, "grants")).filter((g) => !g.revoked).map((g) => g.client_id));
      let full = false;
      await change(ctx, "clients", (clients) => {
        const dynamic = clients.filter((c) => c.registered === "dynamic");
        if (dynamic.length < DYNAMIC_MAX) return [...clients, client];
        const kept = clients.filter((c) => c.registered !== "dynamic" || approved.has(c.client_id) || now - (Number(c.created) || 0) < DAY);
        if (kept.filter((c) => c.registered === "dynamic").length >= DYNAMIC_MAX) { full = true; return clients; }
        return [...kept, client];
      });
      if (full) return fail(429, "temporarily_unavailable", "too many apps have registered; try again later");
      return { status: 201, body: { client_id: client.client_id, client_name: client.client_name, redirect_uris: uris, token_endpoint_auth_method: "none", grant_types: ["authorization_code", "refresh_token"], response_types: ["code"] } };
    },
    /**
     * Implements operation oauthRevoke.
     *
     * Revokes a token; a refresh or personal token takes its whole grant with it. Always answers 200 so it reveals nothing about the token.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @param {object} req  req.body.token: the token to revoke.
     * @returns {Promise<object>}  {}.
     */
    async oauthRevoke(ctx, req) {
      let whole = null;
      await change(ctx, "tokens", (tokens) => {
        const t = tokens.find((x) => x.hash === hash((req.body || {}).token));
        if (!t) return tokens;
        if (t.kind !== "access") { whole = t.grant; return tokens; }
        return tokens.map((x) => (x === t ? { ...x, revoked: true } : x));
      });
      if (whole) await revokeGrant(ctx, whole);
      return {};
    },
    /**
     * Implements operation oauthGrantList.
     *
     * Lists the approvals the signed-in person has given and not revoked: which app, which resource, which scopes.
     *
     * @param {object} ctx  Platform context (spec/13); ctx.user.
     * @returns {Promise<object>}  { items }.
     */
    async oauthGrantList(ctx) {
      const me = ctx.user ? ctx.user.id : null;
      return { items: (await read(ctx, "grants")).filter((g) => g.user === me && !g.revoked).map((g) => ({ id: g.id, client_id: g.client_id, client_name: g.client_name, resource: g.resource, scopes: g.scopes, site: g.site, created: g.created })) };
    },
    /**
     * Implements operation oauthGrantRevoke.
     *
     * Takes an app's access away: the grant and every token issued under it stop working at once.
     *
     * @param {object} ctx  Platform context (spec/13); ctx.user may revoke only their own grants.
     * @param {object} req  req.params.id: the grant id.
     * @returns {Promise<object>}  { revoked: id }, or 404.
     */
    async oauthGrantRevoke(ctx, req) {
      const me = ctx.user ? ctx.user.id : null;
      const g = (await read(ctx, "grants")).find((x) => x.id === req.params.id && x.user === me && !x.revoked);
      if (!g) return { status: 404, body: { error: "not found" } };
      await revokeGrant(ctx, g.id);
      return { revoked: g.id };
    },
    /**
     * Implements operation oauthPersonalTokenCreate.
     *
     * Issues a token for a headless client (stdio MCP, a script) without the browser flow, for one resource and its scopes; the raw token is returned once.
     *
     * @param {object} ctx  Platform context (spec/13); ctx.user.
     * @param {object} req  req.body: { label, resource, scope, site, expiresInDays }.
     * @returns {Promise<object>}  { id, token, scope, resource, expires }, or a 400 { error, error_description }.
     */
    async oauthPersonalTokenCreate(ctx, req) {
      const b = req.body || {};
      const resource = (await resources(ctx)).find((r) => r.resource === b.resource);
      if (!resource) return fail(400, "invalid_target", "resource is not something this server issues tokens for");
      const scopes = pickScopes(resource, b.scope);
      if (!scopes) return fail(400, "invalid_scope", `scope must be from: ${resource.scopes.map((s) => s.scope).join(" ")}`);
      const days = b.expiresInDays === undefined || b.expiresInDays === null ? null : b.expiresInDays;
      if (days !== null && !(Number.isInteger(days) && days >= 1 && days <= 365)) return fail(400, "invalid_request", "expiresInDays is a whole number from 1 to 365");
      const now = ctx.now();
      const grant = { id: newId("grant-"), user: ctx.user ? ctx.user.id : null, client_id: "personal", client_name: clean(b.label).slice(0, NAME_MAX) || "Personal token", resource: resource.resource, resourcePlugin: resource.plugin, scopes, site: b.site || null, created: now, revoked: false };
      await change(ctx, "grants", (grants) => [...grants, grant]);
      const token = rand("hax_pt_");
      const expires = days === null ? null : now + days * DAY;
      await change(ctx, "tokens", (tokens) => [...tokens, { id: newId("tok-"), hash: hash(token), kind: "personal", grant: grant.id, expires, revoked: false }]);
      return { id: grant.id, token, scope: scopes.join(" "), resource: resource.resource, expires };
    },
    /**
     * Implements operation oauthResourceList.
     *
     * Lists what tokens can be issued for (every configured oauth.resource implementer) and the scopes each accepts.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @returns {Promise<object>}  { items }.
     */
    async oauthResourceList(ctx) {
      return { items: await resources(ctx) };
    },
  },
  hooks: {
    /**
     * Implements hook rest.before.request.
     *
     * Drops any x-hax-oauth-grant header a client sent; for a request carrying one of this plugin's tokens, refuses it unless the token is live and the resource it was issued for allows the call, then passes the grant on in that header.
     *
     * @param {object} ctx  ctx.subject: the incoming request ({ method, path, operationId, plugin, headers }).
     * @returns {Promise<object>}  the request with the grant header set or removed, or a veto (401 bad token, 403 not allowed).
     */
    "rest.before.request": async (ctx) => {
      const s = ctx.subject;
      const headers = { ...(s.headers || {}) };
      delete headers[GRANT_HEADER];
      const m = /^Bearer\s+(hax_(?:at|pt)_[0-9a-f]+)$/i.exec(String(headers.authorization || ""));
      if (!m) return { ...s, headers };
      const t = (await read(ctx, "tokens")).find((x) => (x.kind === "access" || x.kind === "personal") && x.hash === hash(m[1]));
      const grant = t && !t.revoked && (!t.expires || t.expires > ctx.now()) ? (await read(ctx, "grants")).find((g) => g.id === t.grant && !g.revoked) : null;
      if (!grant) return ctx.veto("invalid, expired or revoked token", 401);
      const verdict = await ctx.contracts.call("oauth.resource", "check", { grant: pub(grant), request: { operationId: s.operationId, method: s.method, path: s.path, plugin: s.plugin, site: s.site || null } }, { plugin: grant.resourcePlugin });
      if (!verdict || verdict.allow !== true) return ctx.veto((verdict && verdict.message) || `this token may not call ${s.operationId}`, 403);
      headers[GRANT_HEADER] = JSON.stringify(pub(grant));
      // core takes the request from here as this person (spec/06, rest.before.request)
      return { ...s, headers, user: { id: grant.user } };
    },
  },
};

export default plugin;
