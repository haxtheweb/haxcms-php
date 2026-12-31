# Tiers, priority and enablement

Part of the HAXcms plugin specification (decision source: https://github.com/haxtheweb/issues/issues/3176).

## Tiers, priority, enablement

| Priority | Tier | Location |
|---|---|---|
| 6 | Site | `<site>/_plugins/<id>/` |
| 5 | System contrib | `<HAXCMS_ROOT>/_plugins/<id>/` |
| 4 | System core | the backend's copy of this package, `core-plugins/<id>/` (none today) |
| 3 | System optional | the backend's copy of this package, `optional-plugins/<id>/` |
| 2 | HAXiam contrib | `<HAXIAM_ROOT>/_plugins/<id>/` |
| 1 | HAXiam core | HAXiam `system/plugins/<id>/` (none today) |

Load order is the reverse (lowest first), and a higher tier wins on a name collision.

**Core, optional and contrib.** Core and optional plugins are the ones HAXcms ships: they are reviewed and maintained in this repository and every backend carries them (spec/13). Core is for what every HAXcms needs, so a core plugin is required and always on. Optional plugins are installed with HAXcms but stay off until a site or administrator turns them on. Contrib is everything else: plugins from anyone, installed by an administrator for the whole system or by a site for itself. An installed copy of a shipped optional plugin replaces it, with a warning.

- **Enabled by default** means core and required, nothing else: required core plugins are always on; every other plugin, core or not, is off until enabled (`google-analytics` and `feeds` are optional plugins: when core stops doing what they do, nothing turns them on for a site that already used them; the release notes tell site owners to turn them on, and `legacy.settings` carries the old value over when they do). There is no `defaultEnabled` key. Enabling a plugin on every site at once is a CLI convenience (`hax plugin enable <id> --all-sites`), not a manifest setting.
- **Required** is for core plugins only. An optional or contrib plugin cannot declare itself required; an administrator locks it in deployment config (`<systemConfig>/plugins/plugins.yaml`, its `locked` list), and the dashboard shows it as required. The opposite is the `blocked` list: the plugin cannot be enabled anywhere in that deployment, shown with the reason (HAXiam blocks the MCP plugin this way until it is tested further). A dependency can also make a plugin needed by another plugin.
- **Required plugins cannot be disabled or supplanted.** For other plugins, a same-named plugin at a higher tier loads in priority and the loader warns (log plus a registry entry). A core importer cannot be overridden by a plugin.
- **Auth** may be supplied only by the highest-order context of the deployment profile: HAXiam when `haxiam-managed`, the system when `self-hosted-multi-site`, the site itself only when `single-site`. A site plugin never supplies auth in a multi-site or multi-tenant deployment. Delegated access (the `oauth` plugin issuing tokens for what an already signed-in person may do) is not auth in this sense: it signs no one in (spec/05, OAuth).
- **Enablement** happens in the system dashboard (plugin list: tier, version, enabled, required, locked, lifecycle, warnings), per site where applicable, and from the CLI. Enabling a plugin auto-enables its dependencies after confirmation (`--y` in the CLI). Disabling a plugin that others depend on is refused (409 with the dependents), and the dashboard shows the dependency in both directions (A requires B, so B cannot be disabled until A is), as Drupal's module list does. If anything fails while enabling (install hook, upgrade step, dependency check), the plugin is turned back off with the reason recorded; no rollback of partial store changes is specified, because failures there are expected to be rare. Disabling a plugin that supplies a theme still in use by any site is also refused (409 listing the sites): the theme must be changed first. This is one reason themes can ship as stand-alone `pack` plugins instead of inside a larger plugin. A plugin that was only enabled because of a dependent is not auto-disabled when the dependent goes away; the dashboard marks it "enabled, not in use" and suggests disabling.
- **Discovery** needs an explicit rescan (admin action and CLI), so adding a plugin does not need a restart. No file watchers. PHP discovers at boot (cached); Node discovers at server start, not at build. The CLI loads Node plugins in-process.
- **Backend code gating.** A per-deployment flag decides which tiers may run backend code. HAXiam production: plugins are written locally and copied by an administrator to test or production, where they load automatically; site-tier backend and front-end code is off. Declarative `pack` plugins need no gate.
- **Failure isolation.** An invalid plugin is disabled with its reason shown. It never stops boot, and the next provider or the core default takes over.
- **Bootstrap.** The loader is irreducible core code.
- **Missing plugins on a site.** A site that references a plugin that is off or absent still works and shows a warning. Anything not required for rendering degrades silently (comments disappear, a restricted theme falls back to a default).
- **Dependencies show how things plug together**, including between required core plugins that always load. They are informational there and enforced like any other. `outline` depends on `git`; if version control were ever swapped for something else, the dependency would point at a contract (for example `vcs`) that `git` implements, so keeping all version-control behavior inside one plugin keeps that possible.
- **Status.** A plugin is `available` (installed on disk), `enabled` and `active`, `enabled` but `inactive` (unmet requirements: every `required` settings field without a value, which core reports itself, plus whatever `plugin.before.requirements` subscribers add, spec/06), `disabled`, or `failed` (turned off after an error while enabling). A warn or error in the log adds a health status shown as a chip.
- **Scope.** A plugin enabled at system level applies to the whole system and sites cannot turn it off. Many plugins are made available at system level through the cascade but enabled site by site; those can be enabled and disabled per site.
- **Lifecycle hooks know where they run.** Turning a plugin on or off for one site runs its lifecycle hooks in that site's engine, with `scope: "site"` and the site's `siteId` in the subject; turning it on for the system runs them once, with `scope: "system"`. A subscription limited with `scopes` runs only where it is listed (spec/06, Scopes). A plugin that sets something up on each site (a region, a page, a starting store) subscribes with `scopes: ["site"]`, so a system enable runs nothing of it.
- **Enable choices.** A plugin may declare `enableOptions`: up to ten fields of the settings-form kind (`boolean`, `select`, `textfield`), each optionally limited to `site` or `system` with `scopes`, asked once when it is turned on. The enable call takes them as `options` (`POST .../plugins/<id>/enable` with `{ "options": { ... } }`); core refuses an unknown key or a value of the wrong kind (400), fills in defaults, keeps the answers on the plugin's record (`options`, `schema/plugin-record.schema.json`) and passes them to its install and enable hooks as `subject.options`, and back to its disable hooks, so they can undo what the choices set up. They are not settings: to choose again, turn the plugin off and on. Like `suggests`, choices make a plugin flexible without making anything required.
- **Every site.** A plugin with `everySite: true` does its work site by site. Its system registry entry says so, and the system screen asks, when it is turned on there, whether to turn it on for every site instead. That answer enables it site by site (`POST /system/api/v1/plugins/<id>/enable` with `{ "everySite": true }`, the same as `hax plugin enable <id> --all-sites`), so each site runs its own hooks and can turn it off again; the answer lists each site's result. Turning it on for the system without that still works and runs only its system-scope hooks.
- **Where a plugin can be turned on.** A manifest's `enableScopes` lists the scopes the plugin can be turned on in: `[system]`, `[site]` or both (the default, so a plugin that says nothing is unchanged). Core refuses an enable in a scope that is not listed (409, "this plugin is not turned on in this scope", before any hook runs), and a plugin list shows only what can be turned on where it is shown: the system screen leaves out site-only plugins, and a site's screen leaves out system-only ones. A plugin already enabled in a scope it no longer lists (an older record) keeps working there and can still be turned off. What HAXcms ships:
    - **System only:** the importers (`importer-*`) and the hidden import helpers. Turning one on adds an import option to the workbench, where sites are made; inside one site it means nothing.
    - **Site only:** `glossary`, `remix-button`, `network-bar`, `feeds` and `google-analytics`: they change one site's content, look, feeds or analytics id.
    - **Both:** `log` (the system log, and a site's own) and the media sources (`youtube`, `vimeo`, `dailymotion`, `flickr`, `giphy`, `unsplash`, `nasa`, `sketchfab`, `ccmixter`), on for everyone or site by site.
- **Site only and every site.** A site-only plugin with `everySite: true` is still listed on the system screen, with one action: turn it on for every site (the `everySite` enable above, which enables it site by site). A plain system enable of it is refused like any other scope it does not list. Without `everySite`, a site-only plugin is not on the system screen at all.
- **Single-site settings.** Where one site is served on its own, the site is the system: there is no workbench to keep system settings in, so Site Settings saves them too (an API key for `youtube`, for example). They are still system settings, written to the system config folder and used by every site that shares it. What the running server serves decides, then the deployment profile. A site never saves them in a `self-hosted-multi-site` or `haxiam-managed` deployment, where its owner may not be the administrator, nor when the system config folder is inside the site's own folder, which is committed and published.
- **Site only means site settings.** A site-only plugin's settings are kept per site: its `settingsScope` is `site` whether or not the manifest says so, and the validator refuses `system` or `both` on it. A system-only plugin's settings are the system's (`site` and `both` are refused).
- **Optional companions and conflicts.** `suggests` lists plugins that add something when present; the install page shows them, and code checks with `ctx.pluginEnabled(id)`. `conflicts` lists plugins known not to work alongside this one; enabling both is allowed with a warning.
- **Same plugin at two tiers.** The more specific copy wins by the cascade (site over system), with a warning that it overrides the other copy and both versions.
- **Disable versus uninstall.** Disabling keeps data and runs no uninstall hooks. The files the plugin generated into a site (`managedFiles`) are not data: turning it off for that site removes them, and turning it on writes them again (spec/13, `files.writeManaged`). Uninstall is offered only after disable, and uninstall purges the plugin's data by design.
- **Skeletons are starting points.** A skeleton's `site.plugins` only decides what is enabled when a site is created from it; changing or removing the skeleton later has no effect on sites made from it.
- **Sites carry their plugin list.** `site.json` records the plugins the site was made with (id, version, scope) and keeps it current on enable and disable. Exporting or duplicating a site carries that list, plus site-scope plugins and their siteData. When the site is added to another deployment, any listed plugin that is missing or older is written to that site's log as a warning.
- **Provenance.** The lock config records two independent flags per plugin: **tested** (the CLI ran the validator, `exec` scan and the plugin's tests) and **signed** (a valid signature from the release workflow or a supplier). Placing a plugin by hand (copying a folder over FTP, local development, then refreshing the plugins page to load it) is allowed and expected, but the plugin shows "not tested" and "not signed", with a note that this is not the ideal path, the CLI commands that would check it, and a link to the reference documentation. Enabling it needs an explicit confirmation that it is not from an official source and may carry risk, the way Windows asks before running an app downloaded directly from the web. Running `hax plugin verify <id>` (or updating through the CLI) clears "not tested" when the checks pass; "not signed" stays until the package is signed.
- **Plugin health.** A plugin with discards, warnings, vetoes, timeouts or detached failures shows a chip on the plugin dashboard, where plugins are enabled and their settings managed. Core keeps the counts and last message itself, so chips work without the log plugin; the log plugin is optional and adds the full history. Site owners and system admins can see it for now; roles and permissions are to be teased out later. A hook that keeps failing keeps running and keeps logging; nothing is auto-disabled after enabling succeeded. The messages themselves go to the log plugin (spec/06).
- **Per-site readiness.** A dependency is satisfied for a site only after the dependency's own per-site upgrade has run. A plugin that depends on a newly extracted core plugin cannot be enabled on an older site until that site's upgrade step has completed.

## The plugin registry

Core keeps track of every installed plugin in one place per scope, and every surface (dashboard, CLI, agents, the publish step) reads that instead of looking at folders.

**What is stored.** Each plugin has one record per scope on the plugin entity, a config entity in HAXcms's entity layer (https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#the-plugin-entity, `schema/plugin-record.schema.json`): the system's at `<systemConfig>/plugins/<id>.json`, and a site's at `<systemConfig>/siteData/<siteUuid>/plugins/<id>.json`. `<systemConfig>` is HAXcms's system config folder (spec/13, Where things live). A site's records are kept at the system level, never in the site folder: a site's own `_config` folder is public (it is cloned, committed to git and published by static builds, https://github.com/haxtheweb/issues/issues/3447), and a record says who enabled what and when. One record per plugin means enabling or setting one plugin never rewrites another's, and every write is atomic and inside the site or system write lock.

```json
{
  "enabled": true,
  "version": "26.11.1",
  "enabledAt": "2026-11-16T21:00:00.000Z",
  "by": "btopro",
  "settings": { "question": "Which era next?" }
}
```

`enabled` is what core recorded on enable (`version`, `enabledAt` and `by` with it) and disable (`false`; the settings stay, so enabling it again finds them). `settings` holds the plugin's non-secret settings for that scope (spec/07); secret fields are never in a record. A record with settings and no `enabled: true` is not enabled.

The deployment's policy is not a plugin record: `<systemConfig>/plugins/plugins.yaml` (`schema/plugin-deployment.schema.json`) holds `locked` (enabled, and cannot be turned off here or in any site) and `blocked` (cannot be enabled anywhere in this deployment). Core only reads it; the deployment writes it.

```yaml
version: 1
locked: []
blocked: [mcp]
```

A plugin is enabled for a site when its system record or that site's record says `enabled: true`, or the deployment locks it, unless the deployment blocked it. In a `single-site` deployment, a static-capable plugin is also enabled for the site when the site's own plugin list names it (below).

**Plugins offered to sites.** A shared deployment (`self-hosted-multi-site`, `haxiam-managed`) decides which plugins its site owners are offered with the `sitePlugins` enabled list, the same kind of setting as the enabled themes, skeletons and blocks: the `sitePlugins` key of the system `config` entity, at `<systemConfig>/settings/sitePlugins.json` (`schema/site-plugins-allowed.schema.json`). The administrator edits it (a JSON file for now; a HAXiam super-admin screen later), and core only reads it.

```json
{ "sitePlugins": ["glossary", "feeds", "youtube", "vimeo"] }
```

- **A list is an allow list:** only the plugins named are offered to sites. A map works like the themes list: `{ "sitePlugins": { "giphy": false } }` offers everything but `giphy`. With no file, every plugin that can be turned on for a site is offered.
- **Not offered** means left out of each site's plugin list, and a site enable answers 409 ("not offered to sites by this deployment") before any hook runs. It is not `blocked`: the administrator can still turn the plugin on for the whole system, or lock it, and it then runs on every site as before. A site that already had it on keeps it until it is turned off there.
- The system registry entry says, per plugin, whether sites are offered it (`offered`), so the system screen can show it.
- **A HAXiam instance decides once for everyone** (`haxiam-managed`, https://github.com/haxtheweb/issues/issues/3561). There `<systemConfig>` belongs to one person, so the instance sets the list, and settings such as API keys, in its own config: `pluginOverrides`, with `sitePlugins` (the same list or map) and `settings` (plugin id to setting to value).
    - It wins over everything in a person's own config, a site's own value included; system settings kept there are not read.
    - A value set there is used by the plugin and nothing else: it leaves the settings form, is not sent to a browser, not written into anyone's config or site, and no request changes it.
    - A plugin that is saved for the whole system (`settingsScope: system`) and has a `required` setting with no value is not offered: it is left out of the site's plugin list, on or off, and turning it on answers 409 as above, before any hook runs. Site owners can't fill the setting in, so nothing asks them to. This goes by the plugin's settings form, never by its name. The site's record stays, so the plugin works again when the value is there.
    - With no list, site owners are offered `log` and `nasa`.
    - An old setting in core's `config.json` (`legacy.settings`, `config:`) is not read or moved, because that file is shared by everyone.
- `single-site` deployments ignore the list: the site is the system. A site's own copy of a plugin (`<site>/_plugins`, tier site) is the site's, not the deployment's to offer, so the list does not apply to it.
- These are the same criteria a Waypoint or Kit supplier is expected to hand a HAXiam deployment later, beside the blocks, plugins and themes it allows, so a supplier can set what a deployment operates with (https://github.com/haxtheweb/issues/issues/3512, https://github.com/haxtheweb/issues/issues/3449).

**A site's own plugin list.** A site carries which static-capable plugins it has on in its public `_config/plugins/enabled.json`, so a site built from its folder alone (`hax site site:build-static` on a static host's build, `hax serve`, a fresh checkout) runs the plugins its owner turned on, though no system config came with it (https://github.com/haxtheweb/issues/issues/3535). It is the `site-plugins` config entity (site scope, location `plugins/{key}.json`, key `enabled`, published with the site):

```json
{ "schemaVersion": 1, "enabled": ["network-bar"] }
```

- **Core writes it, nothing else does.** Turning a plugin whose manifest says `staticCapable: true` on or off for a site adds or removes its id, inside the same site write lock as the site's record, atomically, on every kind of deployment. Ids are kept sorted and unique. A plugin that isn't static-capable is never written to it, and nothing else is: no settings, who or when (those stay on the record at the system level, which is private). A system-wide enable writes no site's list.
- **Only a `single-site` deployment reads it**, where the site is its own HAXcms (the same rule as auth above). There a listed plugin counts as enabled for that site, as its record would. A shared deployment (`self-hosted-multi-site`, `haxiam-managed`) never reads it: importing, cloning or uploading a site never turns a plugin on there by itself; the site's records decide, and the list is kept up to date for when the site is built on its own. A site zip import answers the ids the site had on, and a screen offers them to the person importing it the way it offers a Kit's: each checked, one that can't be turned on here held with the reason. Only the ids the person keeps are sent (`createSite` `build.plugins`), and each goes through the same enable, so `blocked`, `sitePlugins`, `enableScopes` and the target's fit all apply.
- **A listed id still has to be installed, static-capable and not blocked** by the deployment. Anything else in the list (an unknown id, a plugin that isn't static-capable, a malformed file) is skipped with a warning in the log, never an error, so a site always builds.
- **Settings don't travel.** A plugin turned on only by the list has the settings the deployment has for it (none, on a fresh build). One that needs a site setting stays `inactive` there until the setting is set; a plugin meant to work from the list (`network-bar`) needs none.
- Clone and export carry the list with the rest of `_config`; disabling a plugin on the site removes it, so the next published build drops it too.

**What is served.** `GET /system/api/v1/plugins` (both credentials) and `GET /x/api/v1/plugins` (site credentials, for that site) return one entry per installed plugin:

| Field | Meaning |
|---|---|
| `id`, `title`, `description`, `version`, `tier`, `kind` | identity and where the copy in use comes from; `description` is the manifest's, or null |
| `status`, `reason` | `available`, `active`, `inactive`, `disabled`, `failed` or `refused`, with why |
| `enabled`, `required` | whether it is on in this scope, and whether it can be turned off |
| `category` | the manifest's `category`, or null: a plugin list groups by it when the plugin names no `admin.panel.group` |
| `hidden` | the manifest's `hidden: true`: a helper other plugins depend on (`import-source`, `import-frontmatter`), with nothing for a person to choose. A plugin list leaves it out. It is still enabled and disabled like any plugin: when enabling a plugin answers 409 with a hidden plugin among its `dependencies`, the screen turns it on with that plugin after the same confirmation, naming it by its `title`; a hidden plugin that no plugin depends on any more is "enabled, not in use" like any other |
| `unmet` | requirements that keep it inactive: settings to fill in, and what this backend's target cannot give it (spec/14) |
| `unfit` | what this backend's target cannot give it that it cannot do without (spec/14), whether or not it is on. Not empty means it cannot be turned on here: a screen shows it with its switch disabled and the reason |
| `limited` | what it cannot do on this backend's target while still running (spec/14), whether or not it is on, so a screen says it before the plugin is turned on |
| `needs`, `targets`, `staticCapable` | what it needs from a backend, how it fits each target (`full`, `limited`, `no`), and whether it works on a static copy |
| `dependencies`, `dependents` | both directions, so a screen can say why something cannot be turned off |
| `suggests` | plugin ids from the manifest's `suggests` (works better with these), so a screen can offer them when this one is turned on; never turned on for it |
| `settingsForm` | whether it declares a settings form with at least one field (spec/07 7.1) |
| `settingsEditable` | whether that form is saved in this scope: the system saves a `settingsScope` of `system` or `both`, a site `site` or `both`; saving it in the other answers 409, so a screen offers the form only when this is true. A site that is the whole HAXcms saves both (Single-site settings, above) |
| `enableOptions` | the enable choices asked when turning it on in this scope (Enable choices, above), without their `scopes`; an empty list asks nothing |
| `everySite` | the manifest's `everySite`: its work is per site, so the system screen offers to turn it on for every site (Every site, above) |
| `enableScopes` | the manifest's `enableScopes` (both scopes when it says nothing): where it can be turned on (Where a plugin can be turned on, above) |
| `offered` | whether site owners are offered it: `enableScopes` includes `site` and the `sitePlugins` list offers it (Plugins offered to sites, above), and on HAXiam it does not wait for a setting only the instance can make; always true in a `single-site` deployment |
| `enableReauth` | the scope of the fresh sign-in check turning it on asks for (`<id>.enable`, from the manifest's `reauthentication.enable`; spec/05), or null. A screen asks for the check before it sends the enable; an enable without it answers `403` with `code: REAUTH_REQUIRED` and the `scope`, and the plugin stays off. A Kit, an import or anything else that turns plugins on for someone carries no check, so such a plugin is left off for the person to turn on |
| `admin` | its `config/admin.yaml` (spec/07 7.1a): `panel` (`title`, `group`) and `screen` (`operation`, or `element` for one the plugin draws itself), only those keys, or null when it has none; with `settingsForm` it tells the workbench where to offer Configure |
| `sites` | system scope only: the sites that enabled it themselves |

**What changes it.** `POST /system/api/v1/plugins/<id>/enable` and `.../disable` (both credentials) for the system; `POST /x/api/v1/plugins/<id>/enable` and `.../disable` (site credentials) for one site. Each runs the lifecycle in spec/13 section 2 (install hooks on the first enable in a scope, `plugin.before.enable`, requirements), writes the registry file only when that succeeded, and answers with the plugin's registry entry. An enable call may carry `{ "options": { ... } }`, the plugin's enable choices (above); the system enable may carry `{ "everySite": true }` instead, for a plugin with `everySite` (above). The refusals are the ones above: 409 with `dependencies` to enable first, 409 with `dependents`, 409 for a required, locked or blocked plugin, 409 with `unmet` for one that cannot run on this target (spec/14), 404 for one that is not installed. The CLI's `hax plugin enable|disable|list|status` are these calls made in process.

**Nothing loads until it is enabled.** A plugin that is installed and not enabled is `available`: its manifest was read and validated, none of its code was loaded, it has no routes, hooks or registry entries, and it appears only in the registry.
