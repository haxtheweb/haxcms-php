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
- Results are only ever what any visitor may see, whoever asks. Never read `page` without `listed: true` for something that is sent. A source for private records needs a results route of its own that asks for a sign-in.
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
0.1.0 is the first version. Core's own `/x/api/v1/views` and `/displays` routes and its Views screen are still there; when they leave core, this plugin takes the addresses over through `legacy.routes`.
