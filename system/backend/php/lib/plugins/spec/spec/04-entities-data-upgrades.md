# Entities, data stores and upgrades

Part of the HAXcms plugin specification (decision source: https://github.com/haxtheweb/issues/issues/3176).

## Entities, data and upgrades

### 4.1 Entities
- A plugin entity has a `uuid` primary key like every entity.
- **Extension** creates a new entity: `extends: <existing entity>`. It inherits the parent's fields and may add fields, operations, validators and its own storage. The loader enforces that it never breaks the parent: no removed or retyped fields, the same primary key, no dropped operations, auth at least as strict. A violating extension is rejected and the plugin is disabled with the reason shown.
- **Plugin fields on core records.** A plugin may keep values on a page, site or file record it does not own, under `metadata.plugins.<plugin id>` in the record itself (so they travel with the site, like a manifest store). It declares them in `entities.yaml` (`metadata.<type>.fields`, with an optional `form` shown in that record's settings dialog under the plugin's title). On every save core drops fields in a plugin's namespace that the plugin did not declare, or of the wrong type, with a warning; data of a plugin that is not installed is left as it is. publish-scheduler, reading-time and seo-meta use this.
- **Annotation** enriches an entity in transit: namespaced fields (for example `ext.awesome.fireworks`) added on the way out, never stored, ignored if sent back on a write. Persisting anything requires an extending entity with its own storage.
- **Plugin entity storage.** A plugin entity with `store: <store id>` keeps its records in that data store of its own plugin (4.2), so they outlive the request that saved them: the next request's engine reads them back. One store document holds every entity type kept in it, as entity type -> primary key -> record (`{ "glossaryTerm": { "<uuid>": { ... } } }`), and is written whole, like any store, after each save or delete. An entity that extends another and names no `store` of its own is kept in its parent's store. Where the store lives follows its scope (a `site` store is public and published, so a plugin keeps a private entity in a `siteData` store). Records seeded for a test case are kept as given; a backend's `reload` reads the stored records again in place of what it holds in memory (entities-013).
- Plugin entities are listed in `GET /system/api/v1/entities` (with `extends` and the providing plugin) only to callers holding both credentials.
- Entity hooks subscribed to a parent entity also fire for entities that extend it, with the concrete type in `ctx.entityType`, parent before child. A plugin that both extends an entity and subscribes to its parent checks `ctx.entityType` so it does not react to its own records (media-library).

**Shipped records.** A plugin can bring ready-made records of an entity that another plugin defines: a feed plugin ships a view of its items, a Kit's plugin ships the venues or views its site starts with. They come with the plugin rather than being created in the site.

- **The defining plugin opts in** with `shippable: true` on the entity in `entities.yaml`. Such an entity has a `store` and is keyed by `uuid`.
- **The shipping plugin** puts one record per file in `registries/records/<entity>/<name>.yaml` (or `.json`) and lists the defining plugin in `dependencies`, or in `suggests` when it is useful without it. No code is needed, so a `kind: pack` plugin can ship records. A plugin may also ship records of its own shippable entity.
- **Each record has a fixed `uuid`** that never changes between versions, because pages refer to it.
- **They are listed while the plugin is active.** `ctx.entities.get` and `ctx.entities.list` answer them beside the stored ones, each with `shipped: { plugin, title }`, which core adds and never stores. A new plugin version changes its records everywhere at once.
- **They are read-only.** Saving or deleting one is refused (409, with a message saying to make a copy).
- **Make a copy.** The defining plugin offers it: read the record, give it a new `uuid`, save it. `shipped` is dropped on the way, so the copy is the site's own, can be edited, and is not touched by plugin updates or by turning the plugin off. A page that shows the shipped record keeps showing it until someone points it at the copy.
- **When the shipping plugin is off** its records are gone from `get` and `list`. `ctx.entities.shippedBy(type, uuid)` still answers `{ plugin, title, status }` for any installed plugin, reading only its registry files. **A block that shows a record shows visitors nothing at all when the record is missing**: no error, no empty box, and nothing in a static copy. Someone who can edit the site sees a note naming the plugin to turn back on, or, when `shippedBy` answers `null`, that the record no longer exists. An operation that visitors can call answers 404 without naming the plugin.
- **No entity hooks fire** for shipped records: nothing was created or deleted. A defining plugin that writes files from its records subscribes to `plugin.after.enable`, `plugin.after.disable` and `plugin.after.upgrade` and writes them again.
- **Conflicts.** A stored record with the same `uuid` is used instead of the shipped one; between two plugins, the first in load order is used. A record without a valid `uuid`, or missing one of the entity's `requiredFields`, is left out. Each of these is a warning in the log.

**What a view can use.** An entity can say which of its fields a view may list, and becomes a source of the views plugin (`optional-plugins/views`) with no code:

```yaml
glossaryTerm:
  store: terms
  views:
    title: Glossary terms
    fields:
      title: { title: Term, type: text, from: term }
      description: { title: Definition, type: text, from: definition }
```

- **Nothing is offered unless it is declared.** An entity without `views` stays out, and so does a field that is not listed.
- **Fields.** Each has a `title` for people and a `type`: `text`, `tags`, `date` (ISO 8601 or a unix time), `number`, `page` (a page's id), `link` or `image`. One is named `title`. `from` names the entity's field when it is another one. `show: false` keeps a field for filters and sorting. `id` and `search` are taken.
- **Private fields.** `private: true` on a field keeps it to private views. A public view can't show it, filter by it or sort by it.
- **Private entities.** `private: true` makes every view of the entity private, for people who can edit the site. An entity whose store is not in the site's public folder (`site` or `manifest` scope), or that is marked `personalData`, is private whatever it says. The engine decides this, so a wrong declaration can't publish records.
- **`ctx.entities.views()`** answers what the entities of active plugins declare: `{ type, plugin: { id, title }, primaryKey, title, private, fields: [{ name, title, type, from, show?, private? }] }`, in load order. It gives no records.
- **Fields on pages.** A field a plugin keeps on a page (`metadata.page.fields`) can say the same with `view: { title, type, private? }`. The Pages sources then offer it, shown only where it is chosen. Set `private: true` when a visitor should not learn the value from a list. `ctx.entities.viewFields("page")` answers these: `{ name, title, type, plugin: { id, title }, field, private }`, where `name` joins the plugin's id and the field (`publishSchedulerPublishAt`) and the value is at `metadata.plugins.<plugin id>.<field>`.

### 4.2 Data stores
A store is declared in `config/datastores.yaml` and reuses the existing `datastore` storage type with a location template. `<systemConfig>` is HAXcms's system config folder (spec/13, Where things live). The loader accepts only locations inside the plugin's own folder under these roots. Plugins never build paths; they call a storage helper (`storage.site(...)`, `storage.siteData(...)`, `storage.system(...)`).

| Scope | Location | Travels with the site | Examples |
|---|---|---|---|
| `site` | `<site>/_config/data/<plugin>/<store>.json` | yes, and it is published: only data that is safe to make public | popular content by votes |
| `siteData` | `<systemConfig>/siteData/<siteUuid>/<plugin>/<store>.json` | no; export can include it on request | comments, per-user records for that site |
| `system` | `<systemConfig>/systemData/<plugin>/<store>.json` | no | an RSS feed aggregated from 10 sites |
| `manifest` | namespaced slot in `site.json`: `metadata.plugins.<plugin id>.<store id>` | yes | custom fields, OER metadata, plugin settings that belong to the site |
| `package` | `<plugin>/data/<store>.json` (read-only; YAML also accepted) | no; part of the plugin itself | registries and curated content shipped with the plugin (announcements), seed data |

Code reads stores through `ctx.storage.read(storeId)` (and writes with `ctx.storage.write` for every scope except `package`, which changes only when a new plugin version is installed). A change that depends on what is already stored (add a vote, append a comment, bump a counter) goes through `ctx.storage.update(storeId, fn)`, which reads, changes and writes as one step under the store's lock; a backend writes a store file whole to a temporary file and renames it, so a reader never sees half of one (entities-010). A store is still one JSON document: a plugin that expects many thousands of records splits them across stores or keeps an index, until stores gain keyed records. Other files under the plugin's `data/` folder, such as screenshots or locale overlays for package content, are read with `ctx.package.read(path)`, which refuses paths outside `data/`.

An entity with `store:` is kept in that store as one document, so each `ctx.entities.save` writes the whole file. Saving many at once goes through `ctx.entities.saveMany(type, records)`, which writes it once for the list (spec/13).

Notes: `siteData` is keyed by the site UUID, not the name (the site UUID is the root `id` of `site.json`, a UUID v4 that HAXcms already generates), so a rename cannot orphan data. User data lives inside `siteData` or `system` records and never in the site folder. A store marked `personalData: true` supports export and erase by user id, which serves retention policy: records are found by the field named in the store's `userKey` (default `userId`), and core does the export and erase itself, so the plugin writes no code for it. Export and erase are core operations with hooks: `user.before.export` / `user.after.export` and `user.before.erase` (veto, for example a legal hold) / `user.after.erase` (`{ userId, removed: { "<plugin>.<store>": count } }`). Each runs as one transaction, so a plugin that must clean up copies outside its stores notes what it needs in the before hook (the records are gone by the after hook) as a transaction mark: comments records which pages showed the user's approved comments so the published copies can be republished. Data kept outside `personalData` stores is answered through the `privacy.export` and `privacy.delete` core contracts. Clone creates a new site UUID and copies no `siteData`. Archive keeps data under the old UUID, marked archived. Delete cascades. A site's `_config` folder is public: it travels with the site, is committed to git and is copied into static builds (https://github.com/haxtheweb/issues/issues/3447). A `site` store is only for data a plugin can publish; anything private about a site goes in a `siteData` store, which is kept at the system level and never in the site folder (spec/13, Where things live). Clone and export carry the site's `_config`; neither carries `siteData` unless export is asked to include it.

### 4.3 Upgrades
Each plugin's record on the plugin entity holds its installed version per scope (spec/03, The plugin registry). On a version change the loader runs the upgrade steps in order (spec/13, Upgrade steps: a recipe in `migrations/` plus the code in each runtime), before/after hooks fire, and a failure disables the plugin with its reason. Steps may change data models and file system layout. Example: a future views plugin moving definitions out of `site.json` into its store, with a read fallback so older sites keep working (tested by https://github.com/haxtheweb/issues/issues/3175).
