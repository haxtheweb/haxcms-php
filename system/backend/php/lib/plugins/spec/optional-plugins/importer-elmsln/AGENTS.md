# AGENTS.md (importer-elmsln)

## Purpose
A published ELMS:LN or HAXcms site (its site.json and the pages it lists) to JSON Outline Schema items via import.platform.

## Rules
- Return { title, items, files, site?, truncated?, stats } or { error } from convert, and { title, kinds, outline, warnings? } or { error } from inspect; never throw.
- Reach the network only through ctx.fetch: egress is `{ input: url }`, so only the host the person gave answers, during that call. Never build a URL to another host.
- inspect reads site.json and nothing else.
- File paths stay inside the site: no scheme, no `..`, no empty segment. Core's build.files checks still decide what is kept.
- Node and PHP must return identical results: lower-case with ASCII rules, and keep the site.json's own order.
- Fixtures are synthetic (run.fetch in the cases); never commit a real course's site.json or pages.

## Build, test, validate
`node scripts/validate.mjs optional-plugins/importer-elmsln`; `node harness/run-cases.mjs optional-plugins/importer-elmsln`;
`node harness/check/run.mjs optional-plugins/importer-elmsln`; `node scripts/plugin-docs.mjs optional-plugins/importer-elmsln --check`.

## Diagnose
- "no site.json could be read": the address is not the site's root (try the address the site's home page is at), the site is not public, or it answers with something other than JSON.
- "lists no pages (no items)": the file is not a JSON Outline Schema site.json.
- A page says it "could not be read": its location answered an error; `stats.unreachable` counts them. Check the location in site.json against the published files.
- A file is missing: it is not in a page's `metadata.files`, its path leaves the site, or core's media rules refused it (see the import's warnings).
- "Unsupported import platform \"elmsln\"": the plugin is not enabled on this HAXcms.
