# Registries, settings and front-end assets

Part of the HAXcms plugin specification (decision source: https://github.com/haxtheweb/issues/issues/3176).

## Registries and forms

`registries/` holds declarative contributions to registries core already has. Each folder matches a registry; the loader merges them (registries become merge-aware: entries from every enabled provider in cascade order, with provenance, replacement by key, and fallback to the lower provider or core default).

| Folder | Feeds | Format |
|---|---|---|
| `themes/` | theme list (`coreConfig/themes.json` today) | one YAML or JSON file per theme, same fields |
| `skeletons/` | skeleton list | existing skeleton JSON |
| `elements/` | tag-to-file registry (`wc-registry.json`) | one file per tag; `role: block` (insertable, needs `haxProperties`) or `injected` (page singleton, none needed) |
| `locales/` | languages and message overlays | `en.yaml` with only changed keys, merged per key with fallback; when two plugins set the same key, hook priority then the cascade decides, with an overwrite warning |
| `merlin/` | Merlin (super-daemon) options and programs | one YAML declaration per option; `kind: static\|api\|module` (7.2) |
| `webmcp/` | tools for an agent in the person's own browser tab | one YAML declaration per tool; each calls one of the plugin's operations (7.3) |
| `appstore/` | the HAX editor appstore (media providers, upload targets, reusable stax, autoloaded blocks) | JSON fragments of the appstore payload, validated by https://github.com/haxtheweb/appstore-spec (7.4) |
| `records/<entity>/` | read-only records of an entity another plugin defines as shippable (a view, a venue) | one YAML or JSON file per record, with a fixed `uuid` (spec/04, Shipped records) |
| `forms/` | reserved: extensions to existing core forms; plugin settings default to their own panel (see 7.1) | additional fields |
| later | deploy targets, import platforms | same pattern |

### 7.1 Plugin settings
- A plugin's settings are a HAXSchema form (`config/settings.schema.json`) shown on the plugin's own page in the workbench at **admin/plugins/`<id>`** (7.1a), at system level and, where the plugin is site-scoped, at site level.
- Save/read routes follow the same shape: `/system/api/v1/plugins/<id>/settings` and `/x/api/v1/plugins/<id>/settings` (site). Both require authentication; fields flagged secret are never returned.
- **Where a secret may go.** A secret field (`x-secret: true`) names the egress entries its value belongs to with `x-secret-egress`, in the same shapes as `egress` (a host, or `{ setting }` for an address admins enter): `"x-secret-egress": [{ "setting": "apiBase" }]`. `ctx.fetch` and `x-hax-proxy` refuse a request whose URL, headers or body carry that value (as written, URL-encoded or base64) to any other host, checked on every redirect hop, so a mirror that redirects cannot take its key along even to a host the plugin may otherwise reach. A secret without `x-secret-egress` may go to any egress host; the validator warns when such a plugin has more than one egress entry (or an `any` / `input` entry), and refuses an `x-secret-egress` entry that is not in `egress` or one on a field that is not secret. The check is a backstop for mistakes and redirects, not a substitute for the plugin choosing its destination: pokeapi still leaves its key off requests to the public host, which needs none.
- **Who gets mail.** A field with `"x-mail-recipients": true` (a `textfield` or `textarea`) holds the addresses the plugin's mail goes to (`ctx.mail`, spec/13 section 4b). Core checks them when the settings are saved.
- When a setting moves out of core into a plugin, it leaves the core form and appears only in that plugin's panel. Plugin settings are stored outside `site.json` by default (the `site` data store, 4.2), which keeps the manifest from growing further. The `manifest` store stays available for data that must travel inside `site.json`.
- Defaults go in `config/settings.defaults.json` next to the form (`{ property: value }`), because haxProperties fields have no default key; the validator checks every key is a field in the form.
- Settings are saved as part of the plugin's configuration (CMI). When a setting moves from core into a plugin, it is removed from the global form; core migrates the value from its old location (`legacy.settings`, spec/02) the first time the plugin is enabled for a site, before the plugin's own install hook runs.
- Legacy: a plugin may read and interpret an old core location (such as `metadata.site.settings.gaID`) as a fallback, with a one-time `upgrade` step to move it.
- Plugins appear in one admin place, the workbench's Plugins area (7.1a); where the rest of the admin menu goes is not final.

### 7.1a Plugin screens: the workbench Plugins area

Plugins get admin UI in one place, the workbench's **Plugins** area, without shipping front-end code. Core ships the area and one generic screen renderer; each plugin's backend decides what its screen shows.

**The plugin list (admin/plugins).** Core's own screen, in the workbench admin area (app-hax), for system admins.

1. It loads `GET /system/api/v1/plugins` (spec/03) and lists every installed plugin, grouped by `admin.yaml` `panel.group`: title, version, tier, status, health chip, and why it cannot be turned off (required, locked, needed by a dependent) or on (blocked, unmet requirements, not available on this target).
2. Each plugin that can change has an on/off switch. Switches are staged, not sent: a Save button applies them.
3. Save sends `POST .../plugins/<id>/enable` or `.../disable` for each change, dependencies first. Turning on a plugin that needs others lists them and asks before enabling them too.
4. When every call succeeds, the list reloads from the registry in place, at admin/plugins, with a confirmation naming what changed. Nothing else in the workbench moves.
5. When a call is refused (409 with `dependencies` or `dependents`, a failed install), the list still reloads so it shows the real state, and the refusal is shown with its reason. Changes that did succeed stay.
6. An **active** plugin with a settings form or a screen gets a **Configure** button (icon plus label) that opens admin/plugins/`<id>`. So does an **inactive** plugin with a settings form: it is usually waiting on a setting (an API key, listed in its `unmet`), and its page is where that is filled in; its screen is not drawn until it is active. A plugin that is off or failed has none. A settings form counts only in a scope that saves it (`settingsEditable`), so a site's list offers no Configure for settings kept by the system unless the plugin has a screen. The registry says which: each entry's `settingsForm`, `settingsEditable` and `admin` (spec/03), so the list needs no call per plugin.

**The plugin's page (admin/plugins/`<id>`).** Its `panel.title`, status and health, then its settings form (7.1) when it has one, then its screen when `admin.yaml` names one, then its README, skills and prompts (below).

**The screen.** `admin.yaml` `screen.operation` names one of the plugin's own GET operations: system scope, both credentials (the validator checks all three). A plugin turned on site by site only (`enableScopes: [site]`) is configured in Site Settings, Plugins, so its screen is a site-scope GET that requires `bearerAuth` and `siteTokenHeader`, and everything below reads the site's own routes and `openapi.json` instead of the system's. The workbench finds it, and every operation an action names, by operation id in the plugin's own document (`GET /system/api/v1/plugins/<id>/openapi.json`, spec/13 section 5), calls it and draws the answer, a screen document (`schema/admin-screen.schema.json`):

| Block | What the workbench draws | What it sends back |
|---|---|---|
| `notice` | a message with its level | nothing |
| `stats` | a row of labelled counts | nothing |
| `filters` | `simple-fields` fields with their current `values`; a `select` with `multiple: true` takes several options, its value their keys joined with commas | the values as query values, page reset to 1 |
| `form` | fields with their `values` and one button (icon plus label), to add or change one record; with `param`, a Cancel button as well | the fields' values and `body`, to its `operation`; once sent, `param` is cleared from the query. A refused answer keeps what was typed and is shown |
| `table` | a table with its caption, typed columns (`time` in the viewer's locale, `level` as a pill, `code` monospace), optional row checkboxes, an optional `rowAction` button on every row (icon plus label), and paging | `page` and `pageSize` as query values; checked `rowKey` values to actions; a `rowAction` calls the screen again with its `param` set to the row's `rowKey` value |
| `actions` | buttons, each an icon plus a label, with an optional confirm dialog | calls the named operation (below) |
| `trace` | the trace player (`haxcms-trace-player`, from the element registry): one transaction in the spec/06 export format as lanes for the request, hooks, locks and each storage scope, with play, step, speed and a scrubber, and the same events as an ordered list (the default with reduced motion); with `compare`, two transactions side by side with their differences marked, ignoring `ms` and `waitedMs` | nothing; it is redrawn with the screen |
| `compare` | two versions of a page side by side with their differences marked, as words or as source, and a Copy HTML button (icon plus label) on each side; a side whose `source` is `null` has no such page. The source is drawn as text, never rendered as HTML | nothing; it is redrawn with the screen |

- **The backend renders.** Paging, filtering and every action call the screen operation again with the new query, so what is shown is always what the plugin decided for that query. The screen's `query` echoes the values it used (after defaults and limits), and the workbench keeps them in the address, so a reload or a shared link returns to the same view.
- **Actions** call one of the plugin's own operations: `body` as the request body, the checked rows as `ids` when `selection: required`, the current filter values when `filters: true`. An action with `file` asks for one text file first (`accept`, `maxBytes`, `tooBig`): the workbench reads it in the browser, as UTF-8, UTF-16 or Windows-1252, and sends `{ name, text }` as `file` in the body, so core stores and uploads nothing; the plugin checks what it gets. A `download` action offers its formats and saves the answer under the name its `Content-Disposition` gives. Any other action shows the answer's `message`, or its `error` when refused, then redraws the screen with the same query.
- **Plain text only.** Every string in a screen document is text. The workbench never renders a value as HTML, so a log message or a plugin's data cannot inject markup into the admin area. A plugin that needs more than these blocks draws the screen itself (A screen of its own, below).
- **One renderer.** Every screen is drawn by the same core code with the same HAX elements, so screens match the rest of the admin area in spacing, color, dark mode and keyboard use, and fixing the renderer fixes every screen.
- **Checked twice.** The validator checks `admin.yaml` (`schema/admin.schema.json`) and the screen operation; `tests/check-admin-screens.mjs` checks that every screen a plugin's test cases draw matches the schema, in every runtime it ships, and fails a plugin with a screen that no case draws.

**A screen of its own.** Some screens are tools, not lists: a query builder with a live preview, a seating chart. For these, `admin.yaml` names an element instead of an operation:

```yaml
panel:
  title: Views
screen:
  element: views-builder
```

The element is an entry in the plugin's `registries/elements` with `role: admin` and a module under `frontend/dist` (the validator checks all three). Prefer `operation`: core draws it, so it stays consistent and accessible without work from the plugin.

- **Where it appears.** On the plugin's page, in the place an `operation` screen has, below the settings form. A plugin turned on site by site only gets it in Site Settings, Plugins; any other plugin gets it in the workbench.
- **When it loads.** When someone opens the page, never at startup. The contributions response (8.3) lists it among the `admin` elements with `screen: true`; the host imports that address, from its own origin only, then creates the element. If the module fails to load or does not define the tag, the page says so and the settings form still works.
- **How it reaches the server.** The host sets a `pluginHost` property on the element before adding it to the page. The element never handles a token.

| `pluginHost` | What it is |
|---|---|
| `plugin` | `{ id, title }` |
| `scope`, `site` | `site` with `{ id, url }`, or `system` with `null` |
| `call(operationId, { params, query, body })` | calls one of this plugin's own operations in this scope, with the person's credentials added. Resolves to the response body; rejects with an `Error` carrying the answer's message, `status` and `body`. Another plugin's operation, core's or one of the other scope is refused before anything is sent. When the operation asks for a fresh sign-in check (spec/05) the host asks the person, then sends the call again once with the nonce; the element sees only the final answer, and a person who cancels rejects it with `status` 403 |
| `query`, `setQuery(values)` | the screen's own values kept in the address, so a reload or a shared link returns to the same place |
| `setUnsaved(boolean)` | while true, the host asks before the person leaves the screen or closes the dialog |
| `notify(message, level)` | shows plain text in the host's own status line or toast; `level` is `info`, `success`, `warn` or `error` |

- **What it follows.** The page's heading is the host's (`panel.title`), so the element starts at the next heading level. It uses DDD tokens, `simple-fields` for every field, and an icon plus a label on every button; works in dark mode, by keyboard and in a narrow window; and meets the same accessibility standard as the rest of the admin area. Data from its operations is text, never markup, unless the plugin sanitized it. With no `pluginHost` it renders without an error, which is how `hax-plugin-check` loads it.
- **When it is drawn again.** After the plugin's settings are saved the host creates a new element with a new `pluginHost`. Turning the plugin off removes it.

**A menu entry for a screen.** A screen people open often can have its own entry: a contribution (Admin contributions, below) with `action: { kind: screen }`. With `surface: site` and `placement: siteMenu` it is in the site editor's admin menu; with `surface: dashboard` it is in the workbench. It opens the plugin's page.

The log plugin (`optional-plugins/log`) is the first screen: counts by level, filters by level, source and text, export as CSV, JSON, NDJSON or text, and delete selected, matching or all entries, a page at a time. Its Traces view adds Replay on every row, which draws that trace in a `trace` block, and Compare with, which draws a second one beside it (spec/13 7b).

### 7.2 Merlin options and programs

The Merlin contract is documented in https://github.com/haxtheweb/merlin-schema (option schema, program schema, rules for tools registering commands). Plugins do not invent their own shape: a declaration in `registries/merlin/*.yaml` wraps a real MerlinOption (`option:`) and is validated against that repository's `merlin-option.schema.json` (`schema/merlin-declaration.schema.json` here adds the plugin-side wrapper).

- Only options expressible as data are declarable: `super-daemon-run-program`, `hax-super-daemon-insert-tag`, `execute-keyboard-shortcut`, `disabled`, or a custom event name with JSON detail. Options that need live references (`super-daemon-element-method` / `-click` targets) are registered from a plugin module, not declared.
- For `super-daemon-run-program`, `option.value.program` is omitted and a `program:` block says how the host builds it, so the option is listed without loading plugin JavaScript:
  - `kind: static`: `results` are listed MerlinOption rows.
  - `kind: api`: an `operation` from the plugin's own contract, a `query` (`{{input}}` is the search text; the host handles the debounce), an `items` dot path to the array in the response, and a `row` template read per item (`{{path}}` reads that item's fields): title, description, icon, tags, path, eventName and value. Rows bypass `defineOption`, so the host sets any `shortcutLabel`. Logic beyond templates belongs in a `module` program.
  - Declarations stay. The same options can also be registered from frontend code, which is how a plugin does it today when the options do not come from an endpoint; a plugin-served listing of options is expected later.
  - `kind: module`: a `module` under `frontend/dist` and a `factory` export. The host registers the usual lazy `import()` of a `createXProgram(context)` factory, exactly the pattern the existing programs use (`async (input, values) => MerlinOption[]`). The context carries an authenticated call helper for the plugin's operations (`call(route, { method, body, query })`), `upload(file)`, which puts a file the person chose in the site's files the way the editor's own uploads go and answers `{ path, name, uuid }`, and translation helpers. An older editor has no `upload`: check for it.
- `machineName` and `name` are required on programs so they can be launched by machine name. Context arrays, `inline`/`inlineOnly`, `hidden`, `voice` and `shortcut` follow the merlin-schema rules.
- Conformance: module files must pass `merlin-validate --scan` from merlin-schema.

### 7.3 WebMCP tools

WebMCP lets a page offer tools to an agent running in the person's own tab. A plugin adds some with `registries/webmcp/*.yaml`, one tool per file (`schema/webmcp-tool.schema.json`), and core registers them next to its own (https://github.com/haxtheweb/issues/issues/3515, under the ground rules of https://github.com/haxtheweb/issues/issues/3131).

```yaml
name: glossary_terms          # the plugin id with underscores, then what it does
title: Look up the glossary   # for people; the question before a tier 2 tool is titled with it
description: List this site's glossary, each term with its definition.   # for the agent
operation: glossaryList       # one of this plugin's own operations
tier: 0
annotations: { readOnlyHint: true, untrustedContentHint: true }
```

- **A tool is a thin wrapper over an operation**, so an agent can never do more than the person could by hand: the operation's own security, rate limit and handler decide. The inputs come from the operation's path and query parameters and its JSON body, so they are never written twice. They are written out, not `$ref`s, and no two share a name.
- **Tiers.** `0` reads for anyone: the operation is a GET that is `x-hax-public` or has optional security. `1` reads for someone signed in: a GET that takes `bearerAuth`. `2` changes the site: any other method, requiring `bearerAuth` and `siteTokenHeader` together. Bulk changes (tier 3) can't be declared.
- **Every tier 2 call is confirmed by the person first**, in a HAX dialog titled with the tool and listing the values the agent sent. A plugin's operation saves at once, so there is no working copy to review afterwards; declining writes nothing and tells the agent so. `destructive: true` (required for a DELETE) marks the button as one that deletes.
- **Annotations.** Tiers 0 and 1 set `readOnlyHint: true` and say in `untrustedContentHint` whether the answer holds text an author or visitor wrote.
- **Never declare** a tool for accounts, permissions or security settings; those need the person to sign in again.
- **What refuses a tool.** The validator reports each problem. An engine leaves a tool with any problem out, so a plugin loaded without the validator adds nothing it couldn't declare. Core's tool names are reserved.
- **Declarative only.** No plugin JavaScript runs as a tool handler, which keeps every tool checkable. A `kind: module` handler can come later if a plugin needs one.
- **Static copies carry none.** A tool calls an operation, and a static copy has no API to answer it.

## Front-end assets

### 8.1 What exists today (verified in code)
Sites load `./custom/build/custom.es6.js` as a module with an import map scope mapping `@haxtheweb/`. A `metadata.theme.path` not starting with `@` is loaded and preloaded verbatim as a site-relative URL. `wc-registry.json` maps tag to path, and `dynamic-import-registry` always imports `${basePath}${path}` (the one place a verbatim path is needed); `WCAutoloadRegistryFile` already accepts an array. The backend generates the page shell, the registry and preload hints.

### 8.2 Methodology
1. **The asset manifest is the only way a plugin file becomes web-reachable.** `hax plugin build` records every file under `frontend/dist/` with hash, size and content type. The asset id is the path under `frontend/dist/` (so `assets/authImage.png` works). Only an extension allowlist is served; never `src/`, `config/` or `data/`; `nosniff`; dotfiles, traversal and symlink escapes are rejected; a hash mismatch refuses the asset.
2. **Live delivery.** `GET /x/api/v1/plugins/<id>/assets/<assetId>` is the only unauthenticated route reserved for static files; every other plugin route is secured unless it declares `x-hax-public: true` itself. Admin-only assets use the system namespace. The URL carries a content hash, never the HAXcms version. A disabled plugin's assets 404. A plugin may load a file of one it lists in `dependencies` by that same address, relative to its own: `../../forms/assets/forms-form.js`. The other plugin is on whenever this one is, and names the first version it can rely on (`forms@>=0.3.0`).
3. **Caching.** The asset index is built once at load and held in memory (Node). In PHP the existing file-based `Cache` class (`_config/cache/`, with `_config/tmp/` as temp) holds discovery and the asset index; APCu is optional. Responses carry `ETag`, immutable `Cache-Control` for hashed URLs, `304`, build-time brotli and gzip, and a per-plugin size cap enforced by `validate`. The route is rate limited and CDN friendly.
4. **Static delivery.** Only when output calls for them, assets of each plugin enabled for the site and actually used (its theme, elements present in its content) are copied to `files/haxcms-managed/plugins/<id>/` with a `registry.json`; the generated shell then uses site-relative URLs, and names the registry in the same meta tag as a live page. The copy's own `site.json` records `metadata.pluginAssets: [{id, version, assetsHash}]`: what this copy carries (`metadata.plugins` stays what it is on the site, the data plugins keep there, spec/04). The site itself is not changed by publishing it. Remix and export still render because the code travels with the site.
5. **Redistribution.** A restricted asset (a theme with an embedded mark) is copied into the owner's own published site but is never included in a remix or export for others. Content can still be imported from such a site; the receiving site falls back to a default theme with a warning.
6. **Namespacing.** Every plugin declares a `tagPrefix` and may define only tags with that prefix. Core plugins keep legacy tags through the reserved `legacy` block. Browser scoped custom element registries (shipping in Chrome and Edge 146, Safari 26 listing support, Firefox in technology preview, per https://developer.chrome.com/blog/scoped-registries) scope definitions to shadow roots, whereas HAX content uses page-level tags, so the prefix rule stays and scoped registries are a later evaluation.
7. **Editing.** Blocks authors can insert must ship `haxProperties`. Injected singletons (a paywall scrim) need none and arrive through `render.after.body`.
8. **Trust.** Front-end plugin code runs in every visitor's browser. HAXiam production allows it only from admin-installed tiers. Assets are same-origin with no inline script, so a CSP stays enforceable.
9. **Small platform changes this implies:** the shell generator emits the extra registry file and import map scope; `dynamic-import-registry` accepts a verbatim path; theme and element registries merge plugin entries; the publish-time copy step.

### 8.3 Delivery to the editor and pages
A backend delivers what plugins add to the front end through the payloads it already serves, as the reference engine's `frontEnd(baseUrl, { siteToken })` computes them. Apart from the element registry, every plugin file is an absolute URL under the site's own base URL (`https://host/sites/demo/x/api/v1/plugins/<id>/assets/<file>`), because the editor and `dynamic-import-registry` otherwise resolve a path against the CDN base path:

- **Appstore** (`generateAppStore`): `autoloader` gains `tag: { import, haxProperties }` for every `role: block` element of an active plugin, after core's entries. A plugin's blocks are on while the plugin is on: the core block chooser (`enabledBlocks`) lists core blocks only, so it does not filter them. `apps` and `stax` gain the plugins' `registries/appstore` fragments. An app whose `connection.url` is `/v1/plugins/<id>` or starts `/v1/plugins/<id>/` gets the site's protocol, `<host><site path>x/api/v1/plugins/<id>/...`, and the `X-HAXCMS-Site-Token` header.
- **Element registry**: core's `wc-registry.json` stays the built-in file, untouched. A second registry, `GET /x/api/v1/plugins/elements.json` (public, like assets), answers `tag: path` for the elements of every installed plugin that is not refused, not only active ones, so blocks already placed keep rendering after their plugin is turned off; `{}` when there are none. Each path is relative to the registry's own address (`./<id>/assets/<file>`), the format a static copy's `registry.json` uses, so a registry is right on whatever host serves it; `wc-autoload` resolves it there and keeps the same-origin rule. When it is not empty, the page shell a backend generates carries `<meta name="hax-plugin-registry" content="x/api/v1/plugins/elements.json">`, and `wc-autoload` loads every such registry after the built-in one and merges them into one list; built-in tags win. A meta tag rather than an inline script keeps a CSP enforceable (8.2 item 8). A static copy names its own registry the same way (8.2 item 4).
- **Site contributions** (`GET /x/api/v1/plugins/contributions`): `merlin` lists `{ plugin, option, program? }` for each `registries/merlin` declaration of an active plugin, a `kind: module` program's `module` as its asset URL; `admin` lists `{ plugin, tag, import, screen? }` for `role: admin` elements. One with `screen: true` is the plugin's own screen (7.1a): it is loaded when that screen is opened, not with the others. `webmcp` lists the active plugins' tools (7.3), each with the operation's `method`, its `url` relative to the site, `inputs` (which go in the path, the query and the body) and `inputSchema`. This response needs a sign-in, so the tier 0 tools are also at `GET /x/api/v1/plugins/webmcp.json` as `{ tools }`, public like the element registry and empty for a private site; the page shell names it in `<meta name="hax-plugin-webmcp">` when it lists something. The system contributions response carries `merlin` and `admin` for the system engine, its files under `system/api/v1/plugins/<id>/assets/` and the HAXcms root as the base.
- **What blocks track.** `GET /x/api/v1/plugins/xapi.json` answers the `xapi` entries (Element roles) of the plugins that are on, by tag, in the shape of core's own vocabulary; `{}` when there are none. Public, like the element registry, since progress is kept in each visitor's browser. The page shell names it in `<meta name="hax-plugin-xapi" content="x/api/v1/plugins/xapi.json">` when it lists something, and the front end adds the entries to core's. A static copy writes the entries of the blocks it carries to `files/haxcms-managed/plugins/xapi.json` and names that file.
- **Page content.** The front end draws each page's content itself on every page change. When a plugin that is on subscribes to `render.before.content` or `render.after.content`, the page shell carries `<meta name="hax-plugin-content" content="x/api/v1/plugins/content.html?page={id}">`, and for visitors the front end reads the page from there, `{id}` replaced with the page's id, instead of from the page's own file. The answer is the page's stored content after those two stages, run in `dynamic` mode with no user; no other stage runs. It is public, and an unpublished or unknown page is 404; the front end then reads the page's file. Someone signed in always works with the page's stored content, so what a plugin adds is never saved into a page. A static copy writes the same content to `files/haxcms-managed/page-content/<id>.html` (in `publish` mode, with the notices of 8.2 item 4 in place) and names it the same way. A site with no such plugin names nothing and reads its page files.
- The editor imports a same-origin absolute URL as it is, and only same-origin ones: a cross-origin plugin URL is refused like any untrusted autoloader import.

### 8.4 Packages of somebody else's HTML and JavaScript
Some content comes as a whole small website: a SCORM course, an exported simulation. Shown from the site's own origin it could act as whoever is signed in, so `files/` sends every page as a download, with scripts off. A plugin that unpacks such packages says `unpacksPackages: true` and core serves them safely:

- **Where.** Each plugin has one folder, `files/haxcms-managed/packages/<id>/`, and puts each package in a folder of its own there with `ctx.archive.extract`. It is named by the plugin's id, so a manifest cannot name another. Being below `haxcms-managed/`, its contents are never listed as the site's media.
- **`GET /x/api/v1/plugins/<id>/unpacked/<path>`** answers a file of that folder while the plugin is active: no credentials, `404` for anything else, ranges for media, no link followed out of the folder. `unpacked` is a reserved sub-path.
- **An origin of its own, always.** Every answer carries `Content-Security-Policy: sandbox allow-scripts allow-forms allow-modals allow-popups allow-downloads`. Never `allow-same-origin` or `allow-top-navigation`: core decides this and a plugin cannot loosen it. It holds in a frame and when the address is opened on its own.
- **CORS.** A page in an opaque origin asks for its own data and fonts as a stranger, so answers carry `Access-Control-Allow-Origin: *` and `Cross-Origin-Resource-Policy: cross-origin`. The files are public either way.
- **The element** puts the same list in its frame's `sandbox`. In a static copy, which has no route, the frame loads the files themselves and that attribute alone gives the course its own origin. It talks to the package with `postMessage` and checks that a message came from its own frame.
- Frames inside a package each get an origin of their own too, so a package that reaches between its frames does not work this way.

### Authoring

Plugins ship plain ES modules. A site page has no import map that covers a plugin's files yet, so a bare import (`from "lit"`) in `frontend/dist` does not load on a site: an element with no dependencies works as it is, and one that needs the site's own Lit or HAX modules imports them by address, from `WCGlobalBasePath` or `${__appCDN}build/es6/node_modules/` (`optional-plugins/quick-poll` is the example).

A plugin's element speaks the page's language when the plugin ships its words beside it: `frontend/dist/locales/<element>.<language>.json`, one flat JSON object of keys and text per language, with the English in the element's own code. An element built on HAX's `I18NMixin` passes `locales: [...]` to `registerLocalization`, naming the languages it has files for, because the HAX build's translation manifest only lists its own elements. A plain element fetches the file itself. `optional-plugins/quick-poll` does the first and `optional-plugins/comments` the second, both with the same `words.js`. Keep one words file per plugin and language: a static copy carries at most 200 of a plugin's front-end files (a block's `haxProperties` translations do not count). A sentence is one string with `{placeholders}`, never pieces joined in code. Text a site's people wrote (a setting they changed, an author's content) is never translated.

Markup a plugin adds in `render.before.content` or `render.after.content` reaches visitors on the first view and on every page change (8.3, Page content), search engines, readers without JavaScript and static copies. Someone signed in sees the page's stored content. To put something beside every page's content rather than in it, place one element in `render.after.body` and let it act each time a page is drawn (`optional-plugins/page-feedback/frontend/dist/page-watch.js`). A compile/optimize step (hash, minify, asset manifest) runs as part of `hax plugin build` when preparing to ship; there is no required build step during development.

### 7.3 Core settings that may move into plugins later
From `coreConfig/siteFields.json` (the site settings form). Not part of this work; recorded so the extension points are designed against real cases.

| Setting(s) today | Candidate plugin | Note |
|---|---|---|
| `gaID` (Google Analytics ID) | `google-analytics` | first real case; asks through core's consent store (HaxConsent, spec/08) |
| `sw` (service worker), `forceUpgrade` | PWA / offline | optional behavior with a policy side |
| author contact and social links (`phone`, `location`, `website2`, `socialLink`, `socialLink2`) | author profile / social | keep name, email, image, license in core |
| theme banner, palette, accent, icon (`theme.variables.*`) | each theme's own settings | belongs to the theme plugin that defines them |
| `regions` | core, not a plugin | region entities are JOS items in the site's public `_config` folder, stamped into pages at build time; themes keep rendering them through the `site-region` tag (https://github.com/haxtheweb/issues/issues/3408) |
| appstore apps in core (YouTube, NASA image search and others) | one plugin per provider | peeled off into integration plugins, each with its own settings |
| advanced SEO, AI/LLM optimization tuning | SEO / AI optimization plugin | baseline SEO, social cards, sitemap and llms.txt stay in core |
| `lang` | stays core | drives `<html lang>`; translations tooling could be a plugin |
| `private`, `canonical`, `pathauto`, `publishPagesOn` | stay core | baseline platform behavior |

### 7.4 Appstore contributions
HAX already has a format for what a plugin wants to add to the editor: the appstore payload (https://github.com/haxtheweb/appstore-spec), returned by each backend's `generateAppStore` and read by `HaxStore._loadAppStoreData`. Plugins contribute fragments in `registries/appstore/*.json`; the backend merges the fragments of every enabled plugin into the payload it already serves.

- `apps`: media providers and upload targets (an embed provider is an app). Secrets are not shipped or stored in the appstore payload: they live with the plugin, tucked away in its configuration (CMI), and requests that need a key are brokered by the plugin's own route so the browser never sees the key. A fragment points at its own routes with a `connection.url` of `/v1/plugins/<id>`, or one starting `/v1/plugins/<id>/`; the host rewrites it to its own protocol, domain and base path and adds the site token header, the same way the built-in "Local files" app is generated today. The example's appstore app does this. The appstore spec is expected to move away from `{{NAME}}` placeholders in this direction.
- `stax`: reusable content stacks.
- `autoloader`: block availability. A `role: block` entry in `registries/elements/` generates its autoloader entry automatically (`tag -> { import, haxProperties }`), so a plugin does not repeat itself. Platform filtering still applies: HAXcms filters the autoloader by `settings/enabledBlocks.json` when that file exists, and the `onlineMedia` platform setting hides apps without an `add` operation.
- Merge order is the same cascade as plugin loading: core system plugins first, then outward through the tiers. Built-in providers such as YouTube and NASA image search are expected to become plugins themselves.
- Top-level keys only (`status`, `apps`, `stax`, `autoloader`); a payload wrapped in `data` is ignored by HAX, and the validator rejects it.

## Skills

Plugins ship agent skills in the agentskills.io `SKILL.md` format the site boilerplate already uses (`.well-known/agent-skills/index.json`, discovery schema 0.2.0), one folder per skill under `skills/<name>/`, declared in the manifest with an audience:

- `audience: site`: helps an agent working on a site that has the plugin enabled (authoring with the plugin's elements, using its content types). When the plugin is enabled for a site, the site rebuild adds the skill to that site's `.well-known/agent-skills/` with a sha256 digest, next to the boilerplate skills, and removes it on disable. Only `.md`, `.json` and `.txt` files, matching the existing copy rules; subfolders such as `references/` are allowed, as in today's core skills.
- `audience: system`: published in the system's front-end `.well-known/agent-skills` so agents can discover what the deployment offers (for example an MCP plugin describing how to connect). Same file rules as site skills.
- `audience: developer`: helps someone working on the plugin or the system (structure, `hax plugin add`, validation, upgrading). Read straight from the installed plugin package by `create` and coding agents; not copied into the system layer and never published.

Rules the validator enforces: the name starts with the plugin id and a dash (one namespace per plugin), the frontmatter `name` equals the folder, a `description` is present, no machine-specific paths, and undeclared skill folders warn. The example ships one of each.

## AGENTS.md

Every plugin ships an `AGENTS.md`, required by the audit like the README. Plugins are expected to be written and maintained mostly by agents, so it carries everything an agent needs to understand, extend and diagnose the plugin. Recommended sections: Purpose, Layout, Rules, Build/test/validate, Diagnose (what log entries and statuses mean and the commands that fix them), Upgrade notes.

## Docs, skills and prompts on the plugin's page

Skills are for agents and docs for people. The plugin's page in the workbench (admin/plugins/`<id>`, 7.1a) also shows the README, links to view each skill, and the plugin's **prompts** (`docs.prompts`, `schema/prompts.schema.json`): copyable prompts a person can paste into a web or local agent. `diagnose` prompts appear next to the health chip and are filled with the plugin's status, unmet requirements and recent log entries (secrets never included). Prompts are collected through the `register.before.prompts` hook, whose subject starts as the list in `docs/prompts.yaml`; a plugin can add prompts for its current state. The optional core MCP plugin (not required, enabled when wanted) fires the same hook and offers each prompt through MCP's prompts feature unless the prompt sets `mcp: false`, alongside the operations that opted in with `x-hax-mcp: true` (spec/05).

Upgrades rely on one generic upgrade skill and prompt from the spec package (the planned `hax-plugin-upgrade`); a plugin may add its own `kind: upgrade` prompts and Upgrade notes in AGENTS.md for anything specific.

## Tests

Plugins are expected to be generated by agents through the CLI (`hax plugin create` and `add` write test stubs alongside code) and filled in with tests. A plugin ships `tests/cases/*.yaml` (`schema/test-case.schema.json`, the same shape as the spec's conformance cases, optionally naming the `hook` or `operation` under test and the runtimes) plus runtime tests under `tests/nodejs` and `tests/php`. The audit requires tests unless the manifest says `untested: true`, which is shown as the derived tag `untested` on the plugin screen and in listings. Plugins with no backend code (theme and element packs) are exempt from executable cases; front-end code is tested where elements are tested today (web-test-runner in the webcomponents monorepo), and the validator warns when such code ships without tests or `untested: true`.

## Packs and per-site block sets

Front-end assets are enabled in bunches, the way theme packs are: element packs (instructional blocks, quizzing, comments UI, media) are plugins enabled per site. This is about the **authoring side**: the appstore and block list an author sees while editing are assembled at rebuild time from the packs enabled for the site, so authors only see blocks the site uses (the existing `settings/enabledBlocks.json` filter becomes a product of which packs are on). Hydration is unchanged: `wc-registry.json` and the CDN still carry every element, so published and static sites render any block regardless of packs, and plugins only add their own extra entries to load at runtime. Nothing here touches the pillars.

- **Disabling a pack whose blocks are in use.** Allowed. The blocks keep rendering; they just leave the block list, so authors can no longer insert or edit them. The disable step tells the owner which pages contain them ("you placed these blocks on these pages; they will stay but cannot be edited"), since locking complex content in place can be intentional.
- **Skeletons choose packs.** A skeleton lists plugins to enable when a site is created from it (`site.plugins`, a proposed addition to the skeleton schema in https://github.com/haxtheweb/json-outline-schema). A blog skeleton turns on comments; a course skeleton turns on the instructional and quizzing packs, and either can opt into the other later. The example's `awesome` skeleton enables `example`.
- **Recommendations.** Plugins may declare `siteTypes` (course, blog, portfolio, documentation, …). When a new pack or block ships that matches a site's type or the blocks it already uses, the site owner is told through `announcements` ("a new instructional block is available"; "sites like yours also use …"). Agents can make the same suggestions from the plugin's skills and prompts. The source is local first and remote plugin registries later; nothing beyond the `siteTypes` key is specified yet.

### Kits (draft)

**Kit** is the word people see for any starting point a Workbench offers when they create a site; it replaces "Template" in the UI. Under the hood a Kit builds from a **skeleton**, unchanged (https://github.com/haxtheweb/issues/issues/3434). Kits come from:

- **Built-in Kits**: the site templates that ship with HAX (today's skeletons).
- **The blank Kit**: replaces "Start from scratch". A theme and one blank page; its only choice is the theme.
- **Your own Kits**: "Save as template" becomes "Save as Kit".
- **Pack Kits**: a `kind: pack` plugin ships skeletons in `registries/skeletons/`, with what they need around them: a theme, elements, and stax in `registries/appstore/`. Example: a brand Kit with the brand theme, approved elements and department starters.
- **Remote Kits**: Kits from a supplier, the store-of-Kits idea in https://github.com/haxtheweb/issues/issues/213. Which suppliers an install trusts uses the same signed trust lists as Waypoints (https://github.com/haxtheweb/issues/issues/3422).
- **Hosted Kits**: a service with its own experience that builds a site and hands it to a Workbench through "Open in HAX", optionally installing a pack. Nothing in `plugin.yaml` describes it.

A Kit and stax are not the same thing. Stax (`stax` in the appstore payload) are a series of blocks dropped into one page, like a page template. A Kit is a whole starting site, and it can include stax so its pages lay out the way they do today.

**Choices.** A skeleton may carry a top-level `choices` array (`schema/skeleton-choices.schema.json`, proposed for the skeleton schema in https://github.com/haxtheweb/json-outline-schema): the questions asked before the site is created. They live on the skeleton, not on the plugin manifest, so a built-in Kit can ask without being wrapped in a pack.

| `type` | Asks for | `options` | `default` |
|---|---|---|---|
| `text` | a short string | not allowed | string |
| `select` | one of a list (colour variant) | required, `{ value, label }` | one option value |
| `boolean` | yes or no | not allowed | `true` / `false` |
| `pages` | which of the skeleton's pages to include | required; each `value` is a page `id` in `build.items` | list of option values |
| `theme` | the site's theme | optional list of theme tags; left out, any installed theme | a theme tag |

**Who fills the answers in: `createSite`.** The Workbench only draws the picker from `choices` (simple-fields). `createSite` in both backends takes the answers with the skeleton, checks them against its `choices`, and before building fills `{{choices.<id>}}` in the skeleton's text fields and page content, drops the pages a `pages` answer left out (with their children), and sets `site.theme` from a `theme` answer. Every Workbench already has a backend to do this (make runs haxcms-nodejs in a Worker, spec/15), and the CLI and MCP create sites through the same call, so there is one implementation with the usual parity. Missing answers take the `default`; a missing `required` answer without one is refused before anything is written.

The validator checks a pack's skeleton `choices` against the schema, refuses a duplicate choice `id`, a `pages` option that names a page the skeleton does not have, and a `default` that is not one of the choice's options.


## Element roles

`registries/elements/*.yaml` entries take a `role`: `block` (authors insert it; needs `haxProperties`; feeds the appstore autoloader), `injected` (the plugin places it in pages, for example through `render.after.body`), or `admin` (loaded into the dashboard or editor chrome, never into page content). Prefer a dashboard contribution (below) over an `admin` element when existing dashboard elements can do the job.

**What a block tracks (`xapi`).** Learner progress decides whether a page is done, the Insights activity report counts what learners can do, and the editor's "What's tracked" view labels each block. All three read a vocabulary of the blocks core ships. A plugin's block joins it with an `xapi` entry on its registry file:

```yaml
xapi:
  verbs: [answered]                  # answered, attempted, completed, experienced, progressed, interacted
  objectType: http://adlnet.gov/expapi/activities/cmi.interaction
  interactionType: choice            # for a question
  result: [completion, response]     # what a statement carries
  countsTowardCompletion: true       # a page is not done until this block is
  done: voted                        # when that is, in words; required when it counts
```

A block that sends nothing on purpose says so, so "no entry" only ever means nobody has decided:

```yaml
xapi:
  tracks: false
  reason: content to read; there is nothing to answer or finish
  readingCheckpoint: true            # page reading notes when it was on screen
```

- The entry describes statements; it does not send them. The element fires `user-engagement` itself, and a block that counts must send a statement whose `result.completion` is `true` when it is done, or the page can never be.
- Only `role: block` may carry it, and the tag is the entry's own. Core's blocks keep their own entries: a plugin cannot change what a core tag counts for.
- Entries apply while the plugin is on. Turned off, its blocks still render (8.3) but no page waits for them.
- An engine leaves out an entry that breaks a rule the schema has (`harness/xapi-vocabulary.mjs`).

## Admin contributions (dashboard and site)

`registries/dashboard/*.yaml` (`schema/dashboard-contribution.schema.json`) declares UI a plugin adds to an admin surface, rendered by core with elements it already has so the plugin ships no admin code. `surface` says where:

- **`dashboard`** (the default) is app-hax at system scope: a top-bar button or user-menu entry, an optional badge, and a modal of sections, each filled from one of the plugin's own operations and shown as cards. The dashboard renders it with the elements it already has (`simple-icon-button-lite`, `simple-tooltip`, `simple-modal`, `accent-card`, `hax-element-demo`, `simple-icon-lite`), through its API layer so the credentials are added, so plugins reuse the platform's UI instead of shipping their own buttons and dialogs. A badge keeps `{ seenVersion, dismissedVersion }` in user scaffold memory under its `dismissKey`. Merlin options open a contribution with `eventName: hax-dashboard-open` and `value: { plugin, contribution, anchor }`. The validator checks that every operation named exists in the plugin's contract. Announcements uses one for What's New; the example adds a user-menu entry and, below, an Insights section.
- **`site`** is the site editor's admin screens for one site, rendered in the `hax-ui` modal with the HAX UI admin primitives (`HaxUiAdminTokens`, `.hax-ui-pill`; https://github.com/haxtheweb/issues/issues/3180). Only plugins enabled for that site contribute, and a site-surface contribution may call only site-scope operations (the validator checks). Placement is `siteMenu` (an entry in the site editor's admin menu that opens the action) or `slot`, which fills one of the named slots core admin screens promise to keep, the way app-hax keeps its anchors:

| Slot | Screen | What fills it |
|---|---|---|
| `site-settings.panel` | Site settings | a panel after the core panels, from a `modal` action's sections |
| `insights.section` | Insights | an extra section in the Insights navigation, from a `modal` action's sections, shown as cards or rows |
| `insights.action` | Insights | a button in the Insights controls bar; use action kind `run` |

New slots are added to this table and the schema's `slot` list in the same change as the screen that renders them; plugins never target anything else in a core screen. `order` positions entries that share a placement or slot. The outline designer has no slots: its save path stays core's alone. The example plugin adds an Insights section (`registries/dashboard/explosions-insights.yaml`).

An action is a `modal` (sections of cards), a `tour`, `screen` (opens the plugin's own page, 7.1a; the plugin must have a screen, drawn on the same surface), or `run`: one button that calls one of the plugin's operations (`body` may use `{{scope}}`, the screen's current scope) after an optional `confirm`, and shows `done` (which may use `{{field}}` from the response) in the screen's status line, or a toast on the dashboard. A tour's steps highlight dashboard anchors in turn. Anchors come from a fixed list app-hax promises to keep (`topbar`, `create-site`, `site-list`, `site-search`, `site-card`, `user-menu`, `merlin`, `plugins`, as `data-hax-anchor` attributes); plugins never target other parts of the dashboard. A tour keeps its progress in the user's scaffold memory under the badge's `dismissKey`, so it needs no backend (onboarding-tour is a pack).

### Plugin text in other languages

What a plugin says about itself (its name and description, its enable choices, its settings form, its admin panel, and its dashboard, CLI and Merlin entries) is written in English in its own files. `registries/locales/<language>.json` (or `.yaml`) holds the same texts in another language: one flat map of key to text, with only what is translated. A key is where the text is:

| Key | Text in |
|---|---|
| `plugin.title`, `plugin.description`, `plugin.staticFallback`, `plugin.enableOptions.region.title`, `plugin.schedules.0.title` (the first job) | `plugin.yaml` |
| `mail.subject` | `mailText` in `plugin.yaml`, read by `ctx.mail.text` in the site's language (spec/13 section 4b), not by `?lang=` |
| `settings.maxPerHour.title`, `settings.level.options.warn` | the settings form (`configure`) |
| `admin.panel.title`, `admin.panel.group` | `config/admin.yaml` |
| `dashboard.<entry id>.action.steps.0.title` | `registries/dashboard/` |
| `cli.<command>.summary` | `registries/cli/` |
| `merlin.<machineName>.option.title` | `registries/merlin/`, by the option's `value.machineName` |

An item of a list goes by its `property`, else by its number: `settings.reasons.properties.label.title`.

**The backend puts them in.** The plugin registry, contributions, settings, enable and disable routes in both scopes take `?lang=`, the language of the screen that asks. A regional code reads its language (`fr-CA` reads `fr`), by HAX's language registry; no `lang`, English, an unknown language and a missing key all answer English. Only a text that is already there is replaced, never an id, a value or a field that shows data (`card`), and the request's language never becomes part of a path. A screen therefore draws what it is given and knows nothing of translations.

**A block's settings labels** are drawn by the editor from the block's `haxProperties` file, so they are translated beside it: `frontend/dist/locales/<tag>.haxProperties.<language>.json`, with the shape of that file and only its texts, each field named by its `property`, `attribute` or `slot`. The element says where they are and in which languages with a static `haxPropertiesLocales`: `{ localesPath, locales }`. Only the editor asks for them, and a static copy leaves them out.

`node scripts/plugin-text.mjs <folder> --write` writes the English lists translators work from (`en.json`), which no backend reads. The validator refuses a key that names no text. `optional-plugins/quick-poll` has all of it.

## Front-end extension points

The front end mirrors the backend: core front-end code asks for what enabled plugins provide and renders it, the way the backend fires hooks and merges registries. It never imports, names or special-cases a plugin.

| Extension point | Filled by | Where it renders |
|---|---|---|
| `dashboard.topbar`, `dashboard.userMenu` | dashboard contributions (`registries/dashboard/`), or `admin` elements placed with `slot="dashboard-topbar"` / `"dashboard-user-menu"` | app-hax top bar right group; user menu |
| Merlin options and programs | `registries/merlin/` | super-daemon, in the contexts each option lists |
| Editor blocks | `registries/elements/` with `role: block`, per-site packs | HAX block list and appstore |
| Appstore apps and stax | `registries/appstore/` | HAX media and stax browsers |
| Page output | `render.*` hooks (backend) | every rendered page; `injected` elements |
| Themes, skeletons | `registries/themes/`, `registries/skeletons/` | theme picker, site creation |
| `siteMenu`, `site-settings.panel`, `insights.section`, `insights.action` | site-surface contributions (`registries/dashboard/` with `surface: site`) | the site editor's admin menu and the named slots in its screens |
| Core features a plugin can supply | implementers of an advertised core contract (`advertise: true` in `schema/core-contracts.yaml`), by contract name and result name | wherever the core screen that owns the contract shows them: Insights turns on outside link status when some enabled plugin `provides: [link.status]` for `insights.check` |
| Plugin operations | the unified contract | callable from app-hax as `@system/<operationId>` or `@site/<operationId>`, registered from the contract, not from per-plugin alias lists |

**Where the front end gets the list.** One doubly authenticated call, `GET /system/api/v1/plugins/contributions`, returns what the enabled plugins provide for the dashboard (contributions, Merlin declarations, `admin` elements to load), in the language `?lang=` names. `GET /x/api/v1/plugins/contributions` returns the same for one site's admin screens (site-surface contributions and site-scope Merlin declarations), with the site's credentials. Blocks, appstore apps and themes still ride along with the editor's existing appstore and registry payloads. Both responses carry `choices` (below) and `contracts`: for each advertised core contract with an active implementer, `{ provides: [result names], providers: [{ title, provides }] }`. Core screens key on the contract and result names; the titles are only for display, so core code never sees a plugin id it could special-case. A disabled plugin is simply absent from these responses.

**Choices.** A core contract the caller picks one implementer for (`dispatch: chosen`, today `import.platform`) is offered to people, so each implementer says in its `implements` entry what to ask for: `input` (`url`, `upload`, `html`, `xml`), the file types a picker offers (`uploads: [.zip]`) and, when it should not be everywhere, `surfaces` (`admin`, `cli`, `mcp`; all three by default). Both contributions responses carry `choices`: for each such contract with an active implementer offered on `admin`, `[{ id, title, description, input, uploads? }]`. The `hax` CLI and haxcms-mcp list the same for `cli` and `mcp`, by asking `GET /system/api/v1/plugins/contributions?surface=cli` (or `mcp`). The id is there because the person picks one and the import call names it; core screens still never branch on it, they build the form from `input` and `uploads`. A hidden plugin is never offered (the validator refuses one that implements a chosen contract), and the helpers importers share (`import-source`, `import-frontmatter`) implement plugin-defined contracts only, so they never appear. Conformance plat-017 and plat-018.

**Coming soon, not missing.** A core screen that can be extended this way shows the feature disabled, with a muted "Coming soon" or "Needs a plugin" pill and a tooltip saying what it needs, when no implementer provides it; it never hides the gap or names a plugin to install. The plugin list can offer plugins that implement the contract.

**Events.** Contributions and Merlin rows open plugin UI with generic events (`hax-dashboard-open` with `{ plugin, contribution, anchor }`). A plugin that ships front-end code listens for and dispatches its own namespaced events; core code only dispatches generic ones.

## Separation rule and how it is tested

A disabled plugin leaves no trace: its routes 404 and leave the served contract; its entities, Merlin options, dashboard and site-surface contributions, the result names it advertised, CLI commands, skills, prompts, blocks and themes are absent; its hooks do not run; nothing in core front-end or backend code refers to it. Two conformance cases enforce this in every backend: one disables each plugin in turn and checks every surface above; one scans core source for plugin ids, operation ids and tags outside the plugins folders.
