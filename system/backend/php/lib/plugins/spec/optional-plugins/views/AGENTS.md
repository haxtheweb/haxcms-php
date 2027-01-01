# AGENTS.md (views)

## Purpose
Views as entities in a public site store, sources behind one contract, results for core's `site-view`, and the builder screen. Node and PHP answer the same (parity run) and write identical bytes.

## Layout
- `src/nodejs/index.js`, `src/php/Plugin.php`: the same logic twice. Change both together.
- `frontend/dist/views-builder.js`: the screen (spec/07 7.1a, A screen of its own). It reaches the server only through `pluginHost` and draws the preview with core's `site-view`.
- `registries/records/view/`: the views that come with the plugin. `config/contracts.yaml`: `views.source` and `views.snapshots`.
- The block that shows a view on a page is core's `site-view` (webcomponents, `haxcms-elements`), attribute `view`.

## Rules
- `checked()` is the one place that says what a view may be. It runs in the entity hooks and on every shipped view, so no writer gets around it. `misfit()` then holds a saved view to the fields its source has.
- The results of a public view are only ever what any visitor may see, whoever asks. Never read `page` without `listed: true` for something that is sent.
- A private view answers only someone who can edit the site, with `cache-control: private, no-store`. Everyone else gets the 404 of a view that isn't there, so nobody learns that it exists.
- A private view is kept in the `private-views` store (`siteData`), never in the site's public folder: its title and filters can name people. Turning **private** on or off moves it, uuid and all.
- A source marked `private: true` makes every view of it private. Ask the source each time; never trust what the view was saved with.
- `entities.views()` decides which entities are private, not this plugin and not the entity's own word: one kept outside the site's public folder always is.
- A field marked `private` is as good as missing in a public view: `misfit()` refuses it when saving and `run()` drops it when reading, filters included, so the number of results says nothing about it either.
- **Files** names only files and pages a visitor can already open. `fileRecords()` never sends `fullUrl` or anything else the file index holds.
- "Unused" must be true: a new place a file can be used from (a setting, a stored record) belongs in `fileRecords()`.
- A plugin's display is never required: `run()` answers `list` when it is off or the source can't feed it, and the saved view keeps its choice for when it is back.
- A display marked `whole` gets up to 500 records, those nearest today, whatever the view's own number. A calendar of the first 25 would be wrong without saying so.
- A feed is a file (`putFeed()`), never a route, so its address is the same in a static copy. An address once given out is emptied when its feed ends, never left stale, and never says what it was.
- `save()` takes `feed` off a private view and `writeFiles()` skips one anyway. Keep both.
- Private results are never written to a file. `writeFiles()` empties the file of a view that became private.
- "This page" is `@page` in a filter. `pageHere()` answers nothing for a page the person asking can't open: its related pages would give its tags away. Live results are worked out for the page asked for; a file has every page's in `pages`, as places in `records`.
- What visitors filter by comes from the request: `picked()` takes only fields the view offers, and the counts in `choices` are of what the view matches before they chose.
- A field that is only grouped or filtered by is sent with `show: false`. Leave it out of anything drawn, a sheet or a feed.
- A new field of an existing source is `extra: true`, or every saved view that shows all fields changes.
- `site-view` counts and filters the same way for a static copy (`tally()`, `_searchKept()`). Change both together.
- Only fields the source declares are sent (`run()`), whatever else a record carries.
- `viewsResults` names no plugin when it has nothing: a visitor learns nothing from a 404. `viewsMissing` is where someone signed in is told.
- A shipped view's `uuid` never changes: pages refer to it.
- A filter that can't be answered matches nothing. Never drop one quietly: that shows more than was asked for.
- `plugin.after.disable` runs while the plugin being turned off still answers. `writeFiles()` is told which one, and leaves its views and sources out.
- Files are written with `live: false`: a source must not go to the network then.
- Use `ctx.now()`, never the runtime clock.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/views` (Node, PHP and parity); `node tests/check-locales.mjs --write` after changing any English, then translate what changed.

## Diagnose
- A page shows nothing for a view: open the page signed in; the note says why.
- A view lists fewer pages than expected: the others are unpublished or hidden from the menu.
- A static copy shows nothing: the page did not embed the view when the site's files were last written. Save the page or rebuild, then publish.

## Upgrade notes
0.7.0 adds groups, filters for visitors, Show more, "this page", two displays and five sources. It needs `ctx.entities.viewFields()` and template records from the backend, and a `site-view` that draws them; an older one shows the records alone. Nothing to do: a view saved before answers the same.

0.6.0 adds `feed` to a view, and its `.xml` and `.csv` files. A view saved before has it off.

0.5.0 adds displays from plugins (contract `views.display`). It needs a `site-view` that draws them; an older one shows such a view empty. Nothing to do for a saved view.

0.4.0 adds the sources Files, All files and All pages, entities as sources, and fields for private views only. It needs `ctx.entities.views()`, and file records from the backend. Nothing to do: a view saved before answers the same.

0.3.0 adds `download` to a view, and `viewsDownload`. A view saved before has it off.

0.2.0 adds private views and private sources. Nothing to do: a view saved before is public, as it was.

0.1.0 is the first version. Core's own Views screen and its `/x/api/v1/views` and `/x/api/v1/displays` routes are gone. Nothing stored views there and the answers had another shape, so the old addresses are not kept: use `/x/api/v1/plugins/views/...`.
