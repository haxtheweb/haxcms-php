# Spec changelog

Every change to the specification, schema or hook list is recorded here with an **upgrade recipe** and a **fixture**. This is what lets an agent bring an existing plugin forward and prove the result against the conformance suite.

Entry format:

```
## <spec version>
- Change: what changed and why
- Upgrade recipe: exact, mechanical steps for a plugin author or agent
- Fixture: path under tests/fixtures/ that fails before and passes after
```

## 0.1.0 (draft)
- Initial draft. No upgrade recipes needed yet.

### An operation without security is closed at run time; ctx.files refuses server files (0.1.0 draft)
- Change: three rules from a security audit of the backends. (1) spec/05: an operation with no `security` requirement, or `{}` alone, that is not `x-hax-public` asks for both credentials when it is called, and `{}` makes an operation optional only next to a real requirement. Before, only the validator stood in the way, and a plugin loaded without it answered anonymous callers with no rate limit. (2) spec/13: `ctx.files.put` and `ctx.files.remove` refuse a path with a part that starts with a dot and a name with an extension a server may run, in any position (the list core's uploads strip). Before, a plugin that passed on a name from an import could write `files/.htaccess` or `files/shell.php`. (3) spec/08 8.3: a value that came from a request is never an argument of `ctx.exec` on its own; it goes in a file or after `--`. This one is the plugin's to keep, core does not check it.
- Upgrade recipe: a plugin that passes the validator changes nothing for (1). For (2), a plugin that writes names it did not choose (an importer) catches the refusal or cleans the name first; one that needs a dot file or a script under `files/` cannot have it. For (3), move request values out of option position. A backend ports (1) and (2) from the reference engine (`call`, `sitePath`).
- Fixture: routes-012 (fx-no-security, now with a handler in both runtimes) and plat-021 (fx-atomic).

### Theme registry entries name a settings form (0.1.0 draft)
- Change: a theme registry entry may carry `settings`, a path to the theme's settings form relative to its package folder: the same `{ configure: [...] }` file and `settings.defaults.json` beside it that a plugin's `settings` names. Values are a site config document per theme, `_config/themes/<element>.json`, cloned and published with the site (json-outline-schema ENTITIES.md, "Theme settings"; https://github.com/haxtheweb/issues/issues/3467). Theme settings are never secret: a field with `x-secret` is dropped from a theme's form.
- Upgrade recipe: nothing for an existing entry. A theme that wants settings adds the form file to its package and `settings: <path>` to its entry.
- Fixture: none in this package (schema field); json-outline-schema conformance/entities/theme-settings.json THS-01 to THS-25.

### What core takes from a before hook (0.1.0 draft)
- Change: spec/06 gains "What core takes from a before hook": from a page save core takes `content` and `metadata.plugins`, from a site save only `metadata.plugins`, and from an event only the veto. Both backends already work this way. The spec said only "returns the updated subject", which read as if any change were applied. GAPS 31 to 34 list the plugin traps from https://github.com/haxtheweb/issues/issues/3225 that are not in the spec yet (content with the plugin off, the rest of bounded alters, locally modified plugins, capabilities mapped to roles).
- Upgrade recipe: nothing for a plugin that keeps its changes to page content and its own `metadata.plugins.<id>`. A plugin that changed a page's title, the site's title or other core fields from a before hook was already ignored by both backends. It moves that change to a core operation.
- Fixture: none in this package (documents backend behavior); haxcms-nodejs `saveNode` / `saveManifest` and haxcms-php `saveNode` / `saveManifest` take only those fields.

### Core's activity in the log; a plugin's query is the client's (0.1.0 draft)
- Change: spec/13 7a gains `info` rows: a page, file or the site's settings created, saved or deleted; an outline save or bulk page change (one entry per operation, with counts); a site created, duplicated, archived or exported. Written only while a plugin listens; never page content, user names or absolute paths; sign-ins are not activity. The missing-plugin warning also covers a plugin that is limited here. `scope` is `site:<uuid>` for an entry from a site's engine. A backend never hands a plugin a query value of its own routing (haxcms-php's rewrite `op` had hidden every trace behind the log plugin's `op` filter).
- Upgrade recipe: nothing for a plugin. A backend writes the `info` rows from its entity after hooks and site events, and builds a plugin request's query from the client's values only.
- Fixture: none in this package (backend behavior); haxcms-nodejs test/unit/plugin-platform.test.cjs and haxcms-php PluginOutlineHooksTest cover it.

### Imports stream: uploads are handed over by handle, media goes back as archive entries (0.1.0 draft)
- Change: an import no longer holds the upload in memory three times (GAPS 28, https://github.com/haxtheweb/issues/issues/3493). (1) A backend saves an upload to disk and hands it over as `input.files: [{ name, upload, size }]`, with no `data`; `ctx.archive.read` and the new `ctx.archive.list` take that file entry (or `{ name, data }`, or base64 as before) and read the file in place, a part at a time. (2) `ctx.archive.list(source, { match })` answers `{ path: expanded size }` and decompresses nothing. (3) `import.platform` results may name media as `files: [{ path, entry }]`, a path inside `input.files[0]`; core copies it out of the archive into the new site under the same guards, so media never passes through the plugin. (4) The zip guard is per entry: 1 GB and a 200:1 expansion ratio past 1 MB (a zip bomb is refused on the entry), with the 100 MB limit kept for what one `read` returns in memory.
- Upgrade recipe: an importer that read an upload with `ctx.archive.read(String(f.data))` passes the file entry instead, `ctx.archive.read(f, opts)` (PHP `$ctx->archive->read($f, $opts)`). One that read media with `binary: true` to hand it back as `{ path, data }` lists it with `ctx.archive.list` and returns `{ path, entry }` (import-source gives the zip's `prefix` to put before a listed path). An importer that only takes URLs changes nothing.
- Fixture: tests/check-zip.mjs (readers agree across base64, a file entry and a path; list; extractZipEntry; the zip-bomb and per-entry guards); importer-hugo-007 and importer-cartridge-010 (an upload handle in both runtimes, media as entries); the corpus snapshots now carry entries. The harness takes `run.uploads` and `files: [{ file, asUpload: true }]`.

### import.platform has an optional inspect operation (0.1.0 draft)
- Change: `import.platform` lists `operations: [convert, inspect]` and `optional: [inspect]` in `schema/core-contracts.yaml`. `inspect` takes convert's input and answers what convert would bring over, counted (`{ title?, kinds: { <kind>: count }, outline?, warnings? }`), with no page content and no file data, so a screen can show "10 lessons, 5 quizzes, 120 files" before importing (GAPS 30, https://github.com/haxtheweb/issues/issues/3364). A contract's `optional` operations are left out of the validator's "every operation is present" check and of the docs check when a plugin does not have them; the engine already answers nothing for an operation a plugin lacks.
- Upgrade recipe: nothing for an importer that does not count ahead. One that does adds `contracts["import.platform"].inspect(ctx, input)` (Node) and `importPlatformInspect($ctx, $input)` (PHP), each with an `Implements contract import.platform, operation inspect.` docblock, and cases for both runtimes.
- Fixture: the core importers implement it: importer-hugo-006, importer-jekyll-004, importer-astro-004, importer-grav-005 and importer-cartridge-007 to 009 (kinds, the outline of titles, warnings for what is left out). Each counts by running its own conversion without reading the site's media (the SSG importers) and drops page content and file data. A cartridge's media entries are still unpacked, since `ctx.archive.read` has no names-only read.

### import-frontmatter returns typed scalars (0.1.0 draft)
- Change: `import-frontmatter.data` types a plain (unquoted) `true`/`false` as a boolean, a plain decimal number as a number (a whole float as an integer) and YAML `null`/`~` as null, by one rule for YAML, TOML and JSON in both runtimes (`typeOf`). Quoted values, dates, `007`, `0x1F`, `yes` and a whole number past 2^53 stay strings; a JSON float past 2^53 is null. Before, every scalar was a string. Decided in https://github.com/haxtheweb/issues/issues/3364 so `weight` sorts as a number and `draft` is a boolean.
- Upgrade recipe: an importer that compares front matter values with strings reads them through a `scalarText` helper (a boolean or number back to the text it was written with: `true` is `"true"`, `10` is `"10"`, the same in PHP as in Node), as importer-astro, -grav, -hugo and -jekyll do; a check that a value is a string (`typeof v === "string"`, `is_string`) accepts a typed boolean or number too, or a `title: 2024` is lost.
- Fixture: core-plugins/import-frontmatter/tests/cases import-frontmatter-005; every importer's cases and corpus/ are unchanged.

### The log plugin keeps traces; log entries carry their time and scope (0.1.0 draft)
- Change: the log plugin's trace mode (spec/13 7b) is in place. Settings `traces` (off by default) and `maxTraces` (200); a system-scope `traces` store, one record per transaction (`id`, `time`, `trace`, `origin`, `op`, `site`, `status`, `durationMs`, `veto`, `refused`, `events`); a Show filter on its screen that switches to a Traces table (filters by operation and by a veto or refused write; export and delete like the entries); `logTraceList`, `logTraceDelete` and `logTraceExport` (NDJSON in the spec/06 format, `{ trace, origin, site, events }` per line); `rotate` trims traces too. A hook subscription gains `traceSetting`, a boolean field of the plugin's settings form that must be on for its `trace: true` to count (spec/06, Traces), so the log plugin subscribes once and core keeps no recorder while `traces` is off; the validator refuses `traceSetting` without `trace: true` or naming a field that is not a boolean in the settings form. Separately, `flushLog` stamped every entry it handed to `log.sink` with the epoch (`1970-01-01T00:00:00.000Z`) and the scope `system`; it now uses the engine's clock (real in a backend, fixed in the reference) and `site:<uuid>` for an entry from a site's engine. Work for the backends: https://github.com/haxtheweb/issues/issues/3485.
- Upgrade recipe: nothing for a plugin. A backend whose engine is not the reference (haxcms-php) honours `traceSetting` in `traceWanted()` and stamps `time` and `scope` the same way in `flushLog()`; haxcms-nodejs inherits both with its next spec copy.
- Fixture: core-plugins/log/tests/cases log-010 to log-015; tests/check-examples.mjs ("traceSetting without trace: true").

### The registry says which plugins are hidden helpers (0.1.0 draft)
- Change: each plugin registry entry (`GET /system/api/v1/plugins`, `GET /x/api/v1/plugins`) carries `hidden`, the manifest's `hidden: true`. A plugin list leaves a hidden helper out (`import-source`, `import-frontmatter`), and when enabling a plugin answers 409 with a hidden helper among its `dependencies`, the screen turns it on with that plugin after the same confirmation, naming it by its title. Without the field a screen could neither hide the helpers nor tell them apart in a confirmation. spec/03, What is served.
- Upgrade recipe: nothing for a plugin. A backend adds `hidden: manifest.hidden === true` to each registry entry and `hidden` (boolean) to `PluginRegistryEntry` in both OpenAPI documents (haxcms-nodejs inherits it from the reference engine with its next spec copy).
- Fixture: conformance/fixtures/fx-helper-hidden and fx-needs-helper; conformance/cases/targets.yaml load-123. core-plugins/importer-hugo/tests/cases importer-hugo-005 runs the same flow with the real helpers.

### A backend copy comes from a commit main has (0.1.0 draft)
- Change: `scripts/contract-copy.mjs` refuses to make a copy from a commit `origin/main` does not have, so neither backend carries a feature branch's spec. On 2026-12-08 both backends carried a copy from a commit on the trace branch that lacked core's `import.file` (merged an hour earlier), and the next copy conflicted with it. A pre-release copy (seeding the CDN, testing ahead) is still possible on purpose with `--pre-release` or `HAX_SPEC_COPY_PRE_RELEASE=1`, and it says so. A checkout with no `origin/main` (a CI checkout of one commit, as in the backends' copy check) is not refused; it notes that main was not checked. spec/13, Where things live.
- Upgrade recipe: nothing for a plugin. A release or person copying the spec does it from an up-to-date `main` (`git checkout main && git pull`), or adds `--pre-release` when copying something main does not have yet on purpose.
- Fixture: tests/check-contract-copy.mjs (on main, not on main, no origin/main).

### Traces are recorded (0.1.0 draft)
- Change: the reference engine records the spec/06 trace for a transaction while a core or system plugin subscribes to `transaction.after.end` with `trace: true`, and hands it to that subscriber only. spec/06 now says what is recorded: one `hook` event per hook fired (with the plugins that ran), file events with scope-relative paths and the scope roots, `resolve` before site-bound writes, the site write lock as the request layer holds it (the first event after `request`, the last before `response`; a request layer opens the transaction with `lock: { waitedMs }`) and the `ctx.storage.update` lock (in PHP too: the bridge's update holds the engine's lock), a `response` with the transaction's status, and `result: "refused"` for a write outside its scope. A site-tier plugin that asks is listed under `limited` (`hook.trace`). Work for the backends: https://github.com/haxtheweb/issues/issues/3485.
- Upgrade recipe: nothing changes for a plugin. A backend with real files sets `tracesFiles` on its host and records each file it writes (haxcms-nodejs inherits the reference's hook, resolve and update-lock events), and its request layer passes the site lock's wait. A core operation that changes many records (outline save, bulk site edit, page create) opens one transaction for the whole request, before hooks, writes, then after hooks, so `transaction.after.end` fires once after the writes; a backend that answers inside it passes `statusOf` for the `response` status.
- Fixture: conformance/fixtures/fx-trace and fx-trace-plain; conformance/cases/hooks.yaml hook-105 to hook-108 (105 to 107 were prose).

### Core answers import.file for the file types it imports (0.1.0 draft)
- Change: `import.file` in `schema/core-contracts.yaml` lists `core: [.md, .markdown]`. Core answers those itself, for an upload and for a plugin's `ctx.contracts.call` alike, with its own Markdown import (markdown-it 14, html on, linkify off, footnotes; front matter `title`), and the result names `plugin: "core"`. The validator refuses a plugin that implements `import.file` for a core extension. The reference engine gains `coreImportFile(input)`, which a host replaces with its own core code; markdown-it and markdown-it-footnote (MIT) are dependencies and load only when it runs. spec/06 6.2 and spec/13 describe it.
- Upgrade recipe: a plugin that implemented `import.file` for `.md` or `.markdown` drops that entry and lets core answer.
- Fixture: conformance cases plat-019 and plat-020; `conformance/fixtures/fx-core-md`.

### Configure for a plugin waiting on a setting (0.1.0 draft)
- Change: spec/07 7.1a step 6 gives an inactive plugin with a settings form a Configure button too. Inactive usually means a requirement is unmet, most often a setting such as an API key, and the plugin's page is the only place to fill it in; the screen is still drawn only while the plugin is active. The workbench does this in https://github.com/haxtheweb/webcomponents/pull/1761.
- Upgrade recipe: nothing changes for a plugin. A workbench offers Configure when `status` is `inactive` and `settingsForm` is true.
- Fixture: none in this package (front-end behavior); covered by the app-hax tests in that pull request.

### The front-end check has the HAX pieces elements are built from (0.1.0 draft)
- Change: `@haxtheweb/d-d-d`, `@haxtheweb/i18n-manager`, `@haxtheweb/simple-icon` and `@haxtheweb/user-action` are dev dependencies, next to `lit`, so `hax-plugin-check`'s front-end check loads a plugin element built with DDD, i18n, icons and xAPI the way a site's import map would. Before, those imports were answered with an empty module and any element importing a name from them failed to load.
- Upgrade recipe: none. A plugin that imports another HAX package still points `HAX_PLUGIN_CHECK_MODULES` at a folder that has it.

### Validator notes: --strict fails on defects, not on disclosures (0.1.0 draft)
- Change: `hax-plugin-validate` reports gain `notes`. Findings a derived tag already discloses (single runtime, egress to any host, egress to hosts from a setting) and findings about what could not be checked where the validator ran (a package specifier or haxProperties file that is not installed) move from `warnings` to `notes`. `--strict` fails on errors and warnings only (spec/09).
- Upgrade recipe: nothing changes for a plugin. A tool that reads the JSON report and wants these facts reads `notes` or `derivedTags`.

### Candidates chapter: announcements is core, plugins land one pull request each (0.1.0 draft)
- Change: spec/12 no longer lists an `announcements` plugin or an inventory of drafted plugin folders. What's New and tips are core and changed through the `announcements.*.read` and `notifications.*.read` hooks; the first plugin is haxcms-browser's `browser-notifications`, then `log`. Each plugin lands through its own pull request against `main` and does not edit spec/12. spec/15 names the same two plugins.
- Upgrade recipe: none; documentation only.

### Choosing an importer on every surface (0.1.0 draft)
- Change: an implementer of a contract the caller chooses (`import.platform`) says what to ask for in its `implements` entry: `input` (url, upload, html, xml), `uploads` (file types for a picker) and optional `surfaces` (admin, cli, mcp). Both contributions responses carry `choices` for `admin`; the CLI and MCP list `cli` and `mcp`. A hidden plugin is never offered. Engines gain `contractImplementers(name, { surface })` and `contractChoices(surface)`; cases gain `choices` and `implementers: { name, surface }` steps.
- Upgrade recipe: a plugin that implements `import.platform` replaces `implements: [import.platform]` with `- { name: import.platform, input: [...] }`, listing the inputs its convert reads (`input.url` → url, `input.files` → upload, `input.html` → html, `input.xml` → xml) and, for file inputs, `uploads: [.ext]`. The validator now refuses a chosen implementer without `input`, and one that is `hidden`. A backend adds `choices` to its contributions responses and the `contractChoices` adapter method.
- Fixture: `conformance/fixtures/fx-chooser`, `fx-chooser-hidden` (plat-017, plat-018).

### The registry says where to offer Configure (0.1.0 draft)
- Change: each plugin registry entry (spec/03) gains `settingsForm` (it declares a settings form with at least one field) and `admin` (its `config/admin.yaml` panel and screen, or null), so the workbench's Plugins area can show Configure and group plugins without a call per plugin. The workbench resolves the screen operation, and the operations its actions name, from the plugin's own OpenAPI document (spec/07 7.1a).
- Upgrade recipe: nothing changes for a plugin. A backend adds both fields to its registry entries and to `PluginRegistryEntry` in its system and site OpenAPI documents.
- Fixture: conformance/fixtures/fx-admin; conformance/cases/loading.yaml load-122.

### Trace mode for the log plugin (0.1.0 draft)
- Change: spec/13 section 7b specifies the log plugin's trace mode: a `traces` setting (off by default) subscribes it to `transaction.after.end` with `trace: true`, keeps one record per transaction in a `traces` store capped by `maxTraces`, lists them on its screen and exports NDJSON in the spec/06 trace format. It is specified with `core-plugins/log` (step 3 of the landing order, spec/10) and turns on once the engines record traces: the reference engine, haxcms-nodejs and haxcms-php do not build one yet.
- Upgrade recipe: none; the setting is off by default.
- Fixture: conformance cases hook-105 to hook-107; `core-plugins/log` (log-001 to log-009).

### Backends carry a copy of this package (0.1.0 draft)
- Change: haxcms-nodejs and haxcms-php no longer install the spec package; each carries a copy made by the ubiquity release with `scripts/contract-copy.mjs` (`src/lib/plugins/spec/`, `system/backend/php/lib/plugins/spec/`), checked in CI with `--check` (spec/13, Where things live; https://github.com/haxtheweb/issues/issues/3450). `core-plugins/` is part of what the package publishes, so shipped core plugins arrive in both backends with the spec.
- Upgrade recipe: nothing changes for a plugin. A tool that found the spec at `node_modules/@haxtheweb/haxcms-plugin-spec` inside a backend reads the copy instead.
- Fixture: tests/check-contract-copy.mjs.

### Plugin state is the plugin entity, in HAXcms's system config folder (0.1.0 draft)
- Change: what each scope enabled, and each plugin's settings, are one record per plugin on the plugin entity (https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#the-plugin-entity): `<systemConfig>/plugins/<id>.json` for the system and `<systemConfig>/siteData/<siteUuid>/plugins/<id>.json` for a site, `{ enabled, version, enabledAt, by, settings }` (`schema/plugin-record.schema.json`). Backends read and write records through their config entity storage, so writes are atomic, run inside the site or system write lock, and a site id claimed by another site folder reaches nothing. `plugins/plugins.yaml` is now the deployment config only, `locked` and `blocked` (`schema/plugin-deployment.schema.json`, renamed from `plugin-registry.schema.json`); its `enabled` list and `plugins` map are gone, and so is `plugins/config/<id>.json`. `<systemConfig>` is HAXcms's system config folder (`<HAXCMS_ROOT>/_config` on a server, `~/.haxcmsconfig` for desktop and npx, the private store in haxcms-browser), not always `<HAXCMS_ROOT>/_config` (spec/03, spec/04, spec/13, spec/15; https://github.com/haxtheweb/issues/issues/3465, Phase 1B).
- Upgrade recipe: nothing changes for a plugin; it never builds paths. A deployment that locks or blocks plugins keeps writing `plugins/plugins.yaml` and drops `enabled`. Anything that seeded settings by writing `plugins/config/<id>.json` writes `{ "settings": { ... } }` to `plugins/<id>.json` instead (the live check in `harness/check/live-nodejs.cjs` does). No layout before this one was released, so nothing is moved.
- Fixture: haxcms-nodejs `test/unit/plugin-records.test.cjs` and haxcms-php `tests/Unit/PluginRecordsTest.php` (cases PR-01 to PR-10, the same in both).

### Landing order: logging waits for CMI (0.1.0 draft)
- Change: spec/10 step 3 now says logging lands after the config entity (CMI) and the storage resolver (https://github.com/haxtheweb/issues/issues/3465, Phase 1B). The engine (step 1) and `browser-notifications` in haxcms-browser (step 2) store nothing and don't wait.
- Upgrade recipe: none; ordering only.

### Traces: what a transaction did, for replay and conformance (0.1.0 draft)
- Change: a `transaction.after.end` subscription may set `trace: true` and receive `ctx.subject.trace`, the ordered events of the transaction: request, hooks with their result, resolver scope, lock acquired and released, files read, written and deleted (scope-relative paths), and the response status. Core and system-tier plugins only; nothing is recorded unless such a subscription is enabled. Events never hold bodies, tokens, secrets, content or absolute paths (spec/06, Traces).
- Upgrade recipe: nothing changes for existing plugins. The validator refuses `trace` on any other hook.
- Fixture: conformance cases hook-105 to hook-107; a rejection case in tests/check-examples.mjs.

### A site's _config is public; private site config is kept at the system level (0.1.0 draft)
- Change: a site's `_config` folder is public. It is cloned with the site, committed to git and copied into static builds (https://github.com/haxtheweb/issues/issues/3447), so it holds only portable definitions (regions, templates, lineage, theme settings, `site` stores). Private site config moves to the system level: a site's plugin registry is `<HAXCMS_ROOT>/_config/siteData/<siteUuid>/plugins/plugins.yaml` and its plugin settings are `<HAXCMS_ROOT>/_config/siteData/<siteUuid>/plugins/config/<id>.json`, beside the site secrets that were already there (spec/03, spec/04, spec/13, spec/15). spec/04 no longer calls a site `_config` private, and a `site` store is only for data that is safe to publish.
- Upgrade recipe: nothing changes for a plugin; it never builds paths. A plugin with a `site` store that holds anything private moves it to a `siteData` store with an upgrade step (spec/04 section 4.3). Where a backend keeps plugin state is superseded by "Plugin state is the plugin entity" above; no release carried a site's plugin state in its site folder, so nothing is moved.
- Fixture: conformance cases entities-011 and entities-012.

### Registry entries carry description and suggests (0.1.0 draft)
- Change: spec/03 registry entries add `description` (the manifest's, or null) and `suggests` (ids from the manifest's `suggests`), so the Plugins screen can describe a plugin and offer what works well with it. The reference engine's `registry()` returns both.
- Upgrade recipe: nothing breaks; both fields are new.

### Landing order: engine, then browser, then logging (0.1.0 draft)
- Change: spec/10 replaces the browser-first and logging-first landing tables with one order. Step 1 lands the whole engine in both backends with every hook wired to the operation that triggers it and no plugins shipped, so every hook fires into an empty list and nothing changes on a server. Step 2 is haxcms-browser's `browser-notifications`, the only plugin that runs. Step 3 is the `log` plugin, which observes every hook before and after. The three teaching plugins move from `examples/` to `conformance/reference/`: they test the spec and never ship.
- Change: spec/13 section 6 adds core checks per subscriber: a backend's check sees each plugin's return with the plugin's id and keeps what it answers. The reference engine's `fire` takes it as `opts.check(value, pluginId, subjectSoFar)`.
- Upgrade recipe: nothing breaks for a plugin. Paths change: `examples/example`, `examples/data-store` and `examples/minimal-pack` are now `conformance/reference/<name>`, and the package export `./examples/*` is now `./conformance/reference/*`.
- Fixture: `conformance/reference/example` (hooks-007), `conformance/reference/data-store` (entities cases).

### Browser first: notification hooks and shipped plugins in the browser (0.1.0 draft)
- Change: four core hooks for the workbench bell and What's New (`notifications.before.read`, `notifications.after.read`, `announcements.before.read`, `announcements.after.read`). What's New and tips are core now (https://github.com/haxtheweb/issues/issues/3172), so core defines these hooks and the announcements plugin candidate is not needed for them. spec/10 adds the browser-first landing: the loader, registry, targets, settings, `ctx.package.read` and these hooks, with no plugin shipped in either backend, proved by haxcms-browser's `browser-notifications`. spec/13 section 3 lets an embedded runtime hand the backend an already loaded entry module; spec/15 records how shipped plugins load in the browser and decides that haxcms-browser keeps the list of what it ships.
- Upgrade recipe: nothing breaks. A plugin that adds items to the bell or entries to What's New subscribes to `notifications.after.read` or `announcements.after.read` and returns the subject with its additions; core checks them as it checks its own.
- Fixture: `conformance/reference/example` implements the four hooks in both runtimes; haxcms-browser's `plugins/browser-notifications` and its tests.

### Plugin screens, core writes to the log, and the first landing (0.1.0 draft)
- Change: the workbench gets one Plugins area (spec/07 7.1a): the plugin list with staged on/off switches and Save, a Configure button for active plugins, and each plugin's page with its settings form and an optional screen. `config/admin.yaml` now has a schema (`schema/admin.schema.json`) and may name `screen.operation`, a system-scope GET that answers a screen document (`schema/admin-screen.schema.json`) the workbench draws as plain text with HAX elements. Core hands its own server-side failures to the log (spec/13 section 7a). spec/10 lists what the first, logging-first landing implements and which hooks it fires. `core-plugins/log` is the first plugin with a screen: paging, filters, export (CSV, JSON, NDJSON, text) and delete; its default level is now `warn`.
- Upgrade recipe: nothing breaks. `admin.yaml` files with keys other than `panel` and `screen` are now refused: move anything else into the plugin's settings form or a dashboard contribution. To give a plugin a screen, add a GET operation with `x-hax-scope: system` and `security: [{ bearerAuth: [], userTokenHeader: [] }]` that returns a screen document, name it in `admin.yaml` `screen.operation`, and add a test case that calls it; `npm test` runs `tests/check-admin-screens.mjs` over every runtime.
- Fixture: the `log` plugin (log-001 to log-009) lands with step 3 of the landing order, not in this repository's base; `tests/check-examples.mjs` (the four admin.yaml rejections).

### Kits: choices on skeletons (0.1.0 draft)
- Change: a skeleton may carry `choices` (`text`, `select`, `boolean`, `pages`, `theme`), the questions asked before `createSite` builds a site from it; `createSite` in both backends fills in the answers (spec/07 Kits, https://github.com/haxtheweb/issues/issues/3434). A pack ships Kits as skeletons; `plugin.yaml` has no `choices` key.
- Upgrade recipe: nothing breaks; `choices` is optional. To make a skeleton a Kit, add `choices`, use `{{choices.<id>}}` where an answer goes, and run `hax-plugin-validate` on the pack that ships it.
- Fixture: `tests/fixtures/skeleton-choices/valid/*.json` and `invalid/*.json`; `conformance/reference/example/registries/skeletons/awesome.json`.

### Stacks of plugins and the log (0.1.0 draft)
- Change: spec/06 says how plugins stack and how to reach a plugin that may be off (a hook you define, a contract, or the log). Backends deliver log entries to `log.sink` implementers and have a log call for core.
- Upgrade recipe: nothing breaks. A plugin that wrote to the log to be seen should keep doing so; it now reaches the `log` plugin when that is on. A plugin that fired another plugin's hook never worked and still does not: define a contract in the plugin that should be called, or a hook in the plugin where the event happens.
- Fixture: `conformance/fixtures/fx-stack-mid`, `fx-stack-top`, `fx-log-sink` (hooks-021, hooks-022, hooks-023).

### Core events, the cli target and the targets check (0.1.0 draft)
- Change: both backends fire the file, site lifecycle, sign-in and git commit hooks (GAPS 1w lists exactly which and what is not applied). `cli` is a deployment target. `hax-plugin-check` gains a `targets` layer, and `hax-plugin-test` takes `--target`.
- Upgrade recipe: nothing breaks. A plugin whose `targets` lists every target should add `cli` if it is meant for the command line. Run `hax-plugin-check --only targets <plugin>` and read the row: a `full` target whose cases fail is a real problem; a `limited` one is a sentence to put in the plugin's description.
- Fixture: `conformance/fixtures/fx-core-events` (hooks-019, hooks-020); `conformance/cases/targets.yaml` (target-005).

### Outline saves as page events, and the served contract (0.1.0 draft)
- Change: an outline save and a bulk page create fire the page hooks for every page they add, change or remove, inside one bulk transaction whose origin is `saveOutline` or `createNode`; a veto refuses the whole request before anything is written (spec/06, Transactions). The contract of what plugins add is served at `.../plugins/openapi.json|yaml` and per plugin at `.../plugins/<id>/openapi.json|yaml` (spec/13 section 5).
- Upgrade recipe: nothing breaks. A plugin whose `page.before.save` or `page.before.delete` vetoes now also refuses outline saves that include the page; check that the veto message makes sense to someone reordering an outline. A plugin that does expensive work in `page.after.save` should mark and defer when `ctx.transaction.bulk` is true.
- Fixture: `conformance/cases/routes.yaml` (routes-010, routes-011); the outline behaviour is tested in each backend against `conformance/fixtures/fx-probe-a` and `fx-vetoer`.

### Secrets bound to hosts, from the pokeapi plugin (0.1.0 draft)
- Change: settings fields may carry `x-secret-egress` (a list of `egress` entries: hosts or `{ setting }`). `ctx.fetch` and `x-hax-proxy` refuse a request that carries a bound secret's value (URL, headers or body; as written, URL-encoded or base64) to any other host, on every redirect hop. The validator refuses entries not in `egress` and the key on non-secret fields, and warns when a secret could reach more than one egress host without it. The harness records request header names (never values) with each fetch, so cases can check where a key travelled. Shared front-end/back-end logic now lives under `frontend/dist/` instead of `src/shared/`, because only assets reach the browser. spec/05 names the three kinds of appstore provider (pack, proxy plugin, plugin with an operation).
- Upgrade recipe: nothing breaks; secrets without the key behave as before. For a plugin with a secret and more than one egress entry, add `"x-secret-egress": [<the entry the secret belongs to>]` to that field in `config/settings.schema.json`, copied exactly from `egress`, and run `hax plugin validate`. A plugin that kept a shared module in `src/shared/` moves it to `frontend/dist/` and imports it from the Node entry as `../../frontend/dist/<module>.js`.
- Fixture: `conformance/fixtures/fx-secret-host` (plat-011, plat-012) and `conformance/fixtures/fx-secret-bad` (plat-013); `contrib-plugins/pokeapi/tests/cases` (pokeapi-009: a mirror redirecting to an allowed host cannot take its key along).

### Enablement, registry and deployment targets (0.1.0 draft)
- Change: a plugin is enabled only when its scope's `enabled` list names it (or it is required or locked); otherwise it is `available` and loads no code. Core keeps that list in `_config/plugins/plugins.yaml`, serves a registry and answers `enable` / `disable` (spec/03). A backend says which target it is (`ctx.haxcms.target`: server, desktop, browser); needs are derived from the manifest and a plugin the target cannot run is inactive, one it half supports is limited (spec/14). New optional manifest key `targets`. Plugin YAML must read the same in both backends (spec/02 section 2.2). `enable`, `disable` and `settings` are reserved sub-paths.
- Upgrade recipe: run `hax plugin validate`. Quote any value inside `{ }` or `[ ]` that it reports. Rename an operation whose path starts with `/enable`, `/disable` or `/settings`. Nothing else changes for a plugin; a deployment enables the plugins it had by listing them under `enabled`.
- Fixture: `conformance/cases/targets.yaml`, `fx-server-only`; load-120 and load-121; the YAML, reserved-path and target rejections in `tests/check-examples.mjs`.

### OAuth and MCP during the 0.1.0 draft
- Change: new optional core plugin `oauth` (OAuth 2.1 authorization server) defining the `oauth.resource` contract; `mcp` now depends on it and implements `oauth.resource` instead of issuing its own tokens (`mcpTokenCreate`, `mcpTokenList`, `mcpTokenRevoke` and the `X-HAX-MCP-Token` header are gone). `ctx.plugins.list()` entries gain `implements`. New OpenAPI key `x-hax-well-known`.
- Upgrade recipe: a plugin that accepted MCP tokens directly does nothing; one that wants tokens for its own audience implements `oauth.resource` (`describe`, `check`) and lists `oauth` in `dependencies`. Read the verified grant from the `x-hax-oauth-grant` header, never from a client.
- Fixture: `core-plugins/oauth/tests/cases` with `harness/fixtures/demo-resource`; `core-plugins/mcp/tests/cases`.

### Renames during the 0.1.0 draft (for anyone who wrote against an earlier draft)
- Upgrade recipe: rename hook subscriptions and implementations: `rest.request` → `rest.before.request`; `rest.response` → `rest.after.request`; `plugin.requirements` → `plugin.before.requirements`; `register.routes|entities|contracts|prompts` → `register.before.*`; `render.head` → `render.before.head`; `render.content` → `render.before.content`; `render.body.start` → `render.before.body`; `render.body.end` → `render.after.body`; `schedule.run` → a `schedules` entry plus `schedule.before.run` / `schedule.after.run`; `output.alterHead` / `output.alterPage` → `render.before.head` / `render.after`. Remove `defaultEnabled`. Return `ctx.veto(message)` instead of `{ veto, message }`.
- Fixture: `conformance/reference/example` (regenerated from `schema/hook-contracts.json`).

### Additions from the first community plugins (0.1.0 draft)
- Change: `ctx.exec` (list-enforced, no shell, temp `files`); `privacy.consentSetting`; `staticFallback`; `optional` auth spelled `[{}, {bearerAuth: []}]`; response envelope rule (integer `status`, only `status`/`headers`/`body`); render context `mode`; hooks `user.before/after.export` and `user.before/after.erase`; save warnings returned to the caller.
- Upgrade recipe: a plugin that returns a record with `status` and `body` fields keeps working (it is now a plain value); one that relied on such a record being read as a response must return `{ status: <int>, body }`. Spawned commands should move to `ctx.exec(cmd, args)`; credential files go in `files` and are referenced as `{tmp}/<name>`. Nothing else changes for existing plugins.
- Fixture: `contrib-plugins/comments` (envelope, optional auth, erase hooks), `contrib-plugins/rsync-deploy` (exec), `contrib-plugins/plausible-analytics` (consentSetting), `contrib-plugins/a11y-check` (mode, save warnings).

### Additions from the second core batch (0.1.0 draft)
- Change: `x-hax-proxy` declarative operations; core moves `legacy.settings` on first enable; required settings fields are unmet requirements by core; `managedFiles` entries may carry `title`/`type` (advertised in llms.txt); `ctx.site.url`; `ctx.now()`; `entities.list("page", { listed: true })`; render context `cacheable`; core contracts `dispatch: all | chosen`; `import.platform` output `files`; category `publishing`.
- Upgrade recipe: delete `plugin.after.install` code that only copied a `legacy.settings` value and removed the old key, and the `site:*`/`settings:*` capabilities it needed. Delete `plugin.before.requirements` code that only checked a `required` settings field. Replace `Date.now()` / `time()` with `ctx.now()`. Filter pages for anything public with `{ listed: true }` instead of reading `published` yourself. Call `import.platform` with a chosen plugin.
- Fixture: `core-plugins/youtube` (proxy, legacy move, required field), `core-plugins/feeds` (listed, now, advertised files), `core-plugins/page-cache` (cacheable), `core-plugins/importer-wordpress` (chosen dispatch).

### Additions from the last community batches (0.1.0 draft)
- Change: hook `stages` (render.after: transform, seal, store); `egress` / `privacy.recipients` entries `{ setting }` and `{ any, reason }` with derived tags `admin-chosen-hosts` and `reaches-any-host`; dashboard `action.kind: tour` with fixed anchors; locale keys for declarative UI; `ctx.plugins.contract()`; `ctx.entityType`; `ctx.registries.theme()` and theme `colorSchemes`; `entities.yaml` `metadata.<type>.fields` and `form` for plugin fields on core records; no hook re-entry; schedules run as one bulk transaction.
- Upgrade recipe: a plugin that writes its own keys into a page's `metadata` moves them under `metadata.plugins.<id>` and declares them, or core drops them. A render.after subscriber that edits the document says `stage: transform`; one that stores it says `stage: store`. A plugin that sends data to admin-entered URLs replaces fixed hosts with `{ setting }`.
- Fixture: `conformance/cases/platform.yaml` (plat-001 to plat-010) and their `fx-*` fixtures.

### Additions during the 0.1.0 draft (round: importers and docblocks)
- Change: every hook, operation, contract operation, schedule and upgrade implementation needs a docblock whose first line is `Implements hook <name>.` (or operation, contract, schedule, upgrade), directly above it. README "What it implements" tables are generated from them.
- Upgrade recipe: run `node scripts/validate.mjs <plugin>`; for each "missing docblock" error add the block above the named function, then run `node scripts/plugin-docs.mjs <plugin>`.
- Fixture: `conformance/reference/example` (every hook carries one).
- Change: `open-media-apps` split into five contrib plugins; youtube, vimeo, giphy, unsplash and flickr are contrib (no `core: true`).
- Upgrade recipe: a deployment that enabled `open-media-apps` enables `appstore-nasa`, `appstore-sketchfab`, `appstore-dailymotion`, `appstore-wikipedia` and `appstore-cc-mixter` instead.
- Fixture: `contrib-plugins/appstore-nasa`.
- Change: new contract `import.file` (`dispatch: accepts`); `implements` entries may be objects `{ name, accepts }`.
- Upgrade recipe: a file importer that implemented `import.platform` with a file input switches to `import.file` and lists its extensions in `accepts`.
- Fixture: `core-plugins/import-markdown`.

### Additions from the Insights plan (0.1.0 draft)
- Change: admin contributions take `surface: dashboard | site`; site placements `siteMenu` and `slot` with slots `site-settings.panel`, `insights.section`, `insights.action`; `order`; action kind `run`; `GET /x/api/v1/plugins/contributions`; reserved plugin id `contributions`. Core contracts gain `dispatch: provides`, `implements` entries `{ name, provides }`, and `advertise: true`, listed as `contracts` in both contributions responses; new core contract `insights.check`. Transactions gain opt-in `atomic` (`x-hax-transaction: atomic`, `ctx.transaction.run(fn, { atomic: true })`). Shared front-end/backend logic goes in `src/shared/`.
- Upgrade recipe: nothing to change for existing plugins: `surface` defaults to `dashboard`, and transactions stay non-atomic unless asked. A plugin named `contributions` must be renamed. A plugin that rolled back its own partial writes by hand can declare `x-hax-transaction: atomic` on the operation and delete that code.
- Fixture: `conformance/cases/hooks.yaml` (hook-100 to hook-103, `conformance/fixtures/fx-atomic`), `contrib-plugins/link-checker` (link-checker-002), `conformance/reference/example/registries/dashboard/explosions-insights.yaml`.

### Describe hooks: what a site sells (0.1.0 draft)
- Change: new hooks `describe.before` / `describe.after` (spec/06, Describe). Core's schema.org graph says a public site is free to read with a zero-price Offer; `describe.before` lets a plugin add what the site sells (a `Service` or `Product` with its own `Offer`) or change the free-access flag and Offer (a paywall). Core keeps a returned graph only while it is a list of typed nodes and writes it escaped.
- Upgrade recipe: none for existing plugins. A plugin that added its own schema.org `<script type="application/ld+json">` tag in `render.before.head` to describe products or services moves those nodes into `describe.before`, so the page carries one graph and agents don't read two different answers about price.
- Fixture: `conformance/cases/hooks.yaml` (describe-001 to describe-004; describe-002, a site behind a login, is prose: the backends' own tests cover it), `conformance/fixtures/fx-describe`.
