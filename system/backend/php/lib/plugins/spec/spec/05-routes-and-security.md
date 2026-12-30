# Routes and security

Part of the HAXcms plugin specification (decision source: https://github.com/haxtheweb/issues/issues/3176).

## Routes and security

- **Unified OpenAPI contract.** Each plugin's `config/openapi.yaml` is validated, and the platform builds one contract from the enabled plugins. Every path is forced under `/v1/plugins/<id>/` (`/system/api/v1/plugins/...` and `/x/api/v1/plugins/...`; plural in both). Plugins cannot place routes elsewhere or change a core path, a disabled plugin's paths 404, and plugins can build on each other (`authproviders/list` from one plugin, `githubauth/revokeAll` from a dependent). Each plugin's own spec is also served at `/v1/plugins/<id>/openapi.json` and `.yaml`. Which API an operation mounts under is set by `x-hax-scope`: `site` (default; `/x/api/v1/plugins/<id>/`, the site is the request's site) or `system` (`/system/api/v1/plugins/<id>/`), at the document root as a default and overridable per operation. Announcements is system scope.
- **Security is explicit and fail-closed.** Every operation declares `security`; policy is derived from the unified contract. The validator refuses a plugin with an operation that declares none, and a backend holds the same line at run time for a plugin that was loaded without it: an operation with no requirement, or `{}` alone, that is not `x-hax-public` asks for both credentials, and `{}` makes an operation `optional` only next to a real requirement. Levels: authenticated with user token (system), authenticated for a site, `optional` (spelled as an empty requirement next to a real one, `security: [{}, { bearerAuth: [] }]`; anonymous calls reach the handler with `ctx.user = null` and the handler applies a setting-based filter, as comments does for visitors and views will for anonymous reads; `[{}]` alone is rejected, use `x-hax-public: true` for that), and `x-hax-public: true`. `x-hax-public: true` is per operation, flagged by audit, rate limited by the system's built-in limiter, and a per-operation `x-hax-rate-limit` may tighten it. Operations opt in to MCP with `x-hax-mcp: true`: when the optional core MCP plugin is enabled, those operations are offered as MCP tools and the caller's own permissions still apply; nothing is exposed by default. Operation ids and schema names are prefixed with the plugin id; `assets/` and `openapi.*` are reserved sub-paths, and `contributions` is a reserved plugin id (it names the listing routes). An operation that must write everything or nothing declares `x-hax-transaction: atomic` (spec/06, Transactions).
- **Declarative proxies.** An appstore provider or similar plugin that only adds a secret and forwards a search needs no code: a GET operation may carry `x-hax-proxy: { url, query, pass }`. Core calls `url` with the fixed `query` (templates may read `{{settings.<field>}}` and nothing else) plus only the caller's query parameters named in `pass`, and returns the status and body. The host must be in `egress`; the response never includes the settings used. A plugin whose operations are all proxies has no `entry` or `runtimes` and runs the same on every backend (youtube, vimeo, giphy, unsplash, flickr). Pagination that hands the browser a full upstream URL (Vimeo's and Unsplash's `paging.next`) would bypass the proxy and leak or lose the key, so those providers use page-number pagination through the proxy instead. Three kinds of appstore provider follow: a **pack** when the browser can call the upstream API as it is (NASA, Wikipedia); a **proxy plugin** when the only problem is a key (Unsplash); and a **plugin with an operation** when the upstream cannot answer the appstore's browse as asked, key or not: PokeAPI has no search, no images in its list and asks clients to cache, so pokeapi keeps the list in a system store and answers searches itself.
- **Version confidentiality** (https://github.com/haxtheweb/issues/issues/3174) applies unchanged: no route exposes the HAXcms version without both credentials, and unauthenticated entity listings contain only site-scope descriptors.
- **List conventions** follow the existing API: `page.limit`, `page.offset`, `sort`, `filter[...]`, `fields`.

## A fresh sign-in check

Some actions are worth asking "is it still you?" for: saving code that runs for every visitor, turning on a plugin that does. A plugin does not build that itself. It says which of its actions need it, and core does the asking and the checking (https://github.com/haxtheweb/issues/issues/3505).

```yaml
# plugin.yaml
reauthentication:
  save: password-or-passkey      # an action, and the proof it accepts
  enable: password-or-passkey    # reserved: turning the plugin on
```

```yaml
# config/openapi.yaml
/code:
  post: { operationId: customCodeSave, x-hax-reauth: save, security: [{ bearerAuth: [], siteTokenHeader: [] }] }
```

- **Scopes.** The scope of an action is `<plugin id>.<action>`: `custom-code.save`. A plugin can only name its own actions, so its check can never stand in for another plugin's or for one of core's (`user.password`).
- **What the caller does.** It asks core's `session/reauthenticate` for a nonce for that scope, giving the proof (today the account's password), and sends the nonce in `X-HAXCMS-Reauthentication` with the request. A nonce belongs to one user and one scope, lasts 60 seconds and is accepted once.
- **What core does.** Before any hook or plugin code, the backend's route layer checks the nonce for the operation's scope and uses it up, then tells the engine which scope the caller proved. Without it the answer is `403` with `code: REAUTH_REQUIRED` and the `scope`, and nothing of the plugin runs. Who is calling is asked first, so a caller with no credentials gets the usual `401`.
- **What the plugin sees.** Nothing. Its operation runs or it does not; it never receives the nonce, the proof or a key.
- **Turning it on.** With the reserved action `enable`, an enable in any scope needs the check for `<plugin id>.enable` (spec/03). Turning it off never does.
- **The proof.** `password-or-passkey`: whatever the account's strongest proof is. The password today; a passkey once the account has one.
- **Where there is no check.** A deployment that signs people in somewhere else (HAXiam), one that runs without sign-in, the browser and the command line have nothing to check proof against. A plugin with `reauthentication` cannot be turned on there (spec/14, the `reauthentication` need).
- **The validator** refuses an `x-hax-reauth` that is not an action the manifest lists, one that names `enable`, one on a public, optional-auth or proxy operation, and a listed action no operation names.
- **Screens.** A plugin's own screen calls its operations through `pluginHost.call` (spec/07 7.1a). When the answer is `REAUTH_REQUIRED` the host asks the person, gets the nonce and sends the call again, once. The element never sees the nonce.

## Who is visiting

`ctx.user` is the person signed in to edit the site. Most people who use a site are not that person, and on most sites nobody knows who they are. Some deployments do: a private site behind a university's sign-in lets in only people it can name. An operation that needs that name asks for it (https://github.com/haxtheweb/issues/issues/3556).

```yaml
# plugin.yaml
capabilities: ["visitors:identity"]
```

```yaml
# config/openapi.yaml
/sign-off:
  post: { operationId: trainingSignOff, x-hax-visitor: required, security: [{}, { bearerAuth: [] }] }
```

- **What the plugin gets.** `ctx.visitor`: `{ id, displayName }`, or `null` when nobody is known. `id` is what the deployment's sign-in calls the person and stays the same between visits; `displayName` is that id where the sign-in gives no name. There is no role, email address or group in it.
- **It is not `ctx.user`.** A visitor may not edit, and `ctx.visitor` never opens anything `ctx.user` guards. Check `ctx.user` for who may change the site or read what others sent. For someone signed in to edit, `ctx.visitor` is that same person.
- **`required`** answers `401` with `code: SIGN_IN_REQUIRED` when nobody is known, before any hook or plugin code. **`optional`** runs either way.
- **Only where it is asked for.** An operation without `x-hax-visitor`, and any operation of a plugin without the capability, gets `null`. Hooks, schedules and system operations never have a visitor.
- **Where the name comes from.** The deployment's own sign-in, on the server. Core never takes it from the request: not from a header, a query or a body, and a plugin must not either. A request that changes something names its visitor only when it comes from the site's own address.
- **Which sites know.** `ctx.site.knowsVisitors` is true only where the deployment signs every visitor in. Today that is a private HAXiam site on a deployment that turned it on. Everywhere else it is false and `ctx.visitor` is the editor or `null`, so a plugin offers what depends on it only when `knowsVisitors` is true.
- **Answers are not kept.** Every answer of an operation that asks is sent with `Cache-Control: private, no-store`.
- **Say so.** A plugin that keeps the name tells the person before they send anything, and lets the site's editors delete what it kept about one person.
- **The validator** refuses `x-hax-visitor` without the capability, with another value, on an operation that needs an editor's credentials, on a system operation and on a proxy.

## Well-known documents

Some standards fix a URL at the root of the origin (RFC 8615), outside `/v1/plugins/<id>/`. The root belongs to core, so a plugin cannot place a route there; instead a public, system-scope GET operation may carry `x-hax-well-known: <name>` and core also serves it at `/.well-known/<name>` (and at the path-inserted form for a HAXcms installed under a sub-path). Only names core reserves are accepted: `oauth-authorization-server` (RFC 8414), `oauth-protected-resource` (RFC 9728) and `openid-configuration`. One plugin per name; the loader refuses a second claim. The validator checks the name, `x-hax-public: true`, GET and `x-hax-scope: system`.

## Reserved paths

Core answers these itself under `/v1/plugins/`, so a plugin operation cannot use them (the validator refuses one that does): `assets/`, `openapi.json`, `openapi.yaml`, `page/`, `enable`, `disable` and `settings` under `/plugins/<id>/`, the plugin id `contributions`, and `elements.json`, `webmcp.json`, `xapi.json` and `content.html` (the plugin element registry, the WebMCP tools, what blocks track and a page's drawn content, spec/07 8.3 and 7.3). `.../plugins/openapi.json` and `.yaml` are the merged contract for the scope (spec/13 section 5). The registry and enablement routes are in spec/03.

## Delegated access and MCP

**Tokens a plugin issued.** A bearer that is not core's own access token is offered to the plugins once, before any route checks who is calling: the system engine fires `rest.before.request` with `{ method, path, operationId, plugin, site, headers, query, body: {}, user: null }` (`path` in lower case; `plugin` and `operationId` only for a plugin's route). A veto is the answer. A returned `user: { id }` makes the request that person's, for this request only: core drops the cookie, never sends out the access token it makes for the rest of the request (`GET session` gives back the token the caller sent), and refuses every session route except reading the session, the user and the connection settings. With no answer the route treats the bearer as it treats any it cannot use. Where IAM signs people in, core offers nothing.

**A page of its own.** `GET /system/api/v1/plugins/<id>/page/<tag>` is a document that holds only one of the plugin's `role: admin` elements, while the plugin is on, for something that has to happen outside the dashboard (oauth's approval page). Core writes the document: it cannot be framed, runs only this server's scripts and talks only to this server. It asks for no credentials; the element signs the person in and every operation keeps its own security.

OAuth 2.1 and MCP are plugins, not part of this contract. What the contract gives them is general: `x-hax-well-known` (above), `x-hax-mcp` on operations, provider contracts (spec/06) and `rest.before.request`. Their design notes moved to spec/12, next to the other candidates, and their open questions stay in GAPS.
