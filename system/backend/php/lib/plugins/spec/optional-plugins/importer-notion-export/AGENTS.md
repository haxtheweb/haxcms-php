# AGENTS.md (importer-notion-export)

## Purpose
Notion export (.zip: HTML, or Markdown & CSV) to JSON Outline Schema items via import.platform.

## Rules
- Return { title, items, files?, site?, stats } or { error }; never throw.
- Node and PHP give identical results. In PHP a pattern with `\s` goes through `re()`, which makes it the space JavaScript's is; a `.` over an export's text needs the `s` flag, since the two disagree on what ends a line.
- Nothing of an export is copied as markup. `parseHtml` makes a tree, and only `flow`, `block` and `inline` write HTML, element by element, with every attribute escaped here. A new kind of block is a case in `block`, never a pass-through.
- Never bring people's comments over: `isPeople`.
- Addresses first, content after: every page has its slug before any content is written, so a link always knows where it goes.
- One `archive.read` for each zip in the export: core copies an inner zip out each time.
- Lookups by names from the export are made with `lookup()`, never `{}`.
- Fixtures are synthetic: change `tests/fixtures/make.mjs` and run it. A real export holds people's names and work; never commit one.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/importer-notion-export` (add `--runtime php`). Real exports to try by hand are in the tests of https://github.com/obsidianmd/obsidian-importer and https://github.com/AppFlowy-IO/AppFlowy-Collab.

## Diagnose
- "not a Notion export": a PDF export, or a zip whose files carry no Notion ids.
- A page is at the top level: nothing in the export says where it belongs (no folder, and no page has it as a block).
- A link became text: `stats.links.unresolved`; the page was not in the export.
- A table lacks a column: it was hidden in the view that was exported. The row's own page has it.
- A picture is missing: `stats.links.missingFiles`, or it is on another site.
