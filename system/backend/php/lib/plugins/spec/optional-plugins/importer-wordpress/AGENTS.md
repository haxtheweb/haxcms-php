# AGENTS.md (importer-wordpress)

## Purpose
WordPress export file (WXR) to JSON Outline Schema items via import.platform.

## Rules
- Return { title, items, files?, site?, stats } or { error }; never throw.
- Node and PHP give identical results. Whitespace in PHP content patterns goes through `re()`, which makes `\s` the space JavaScript's is.
- Never read comments or authors into the result, not even as counts by name. Never publish what was a draft, private, scheduled or behind a password.
- No XML library: the scanner takes no document type and no entities but XML's own and numbers.
- Lookups by names from the file are made with `lookup()`, never `{}`.
- Fixtures are synthetic. A real export holds names, email addresses and unpublished writing; never commit one.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/importer-wordpress` (add `--runtime php`). For a real export without anyone's details, use WordPress's theme unit test data (https://github.com/WPTT/theme-unit-test, GPL, so it is not kept here).

## Diagnose
- "not a WordPress export": the file is a feed (`/feed/`) or another plugin's backup. Tools > Export makes the right one.
- Images are missing from the new site: the old site no longer serves them. The import names each one.
- A page is in an odd place: its parent was not in the export, or no menu names it.
- Text in brackets went missing: it had attributes or a closing twin, so it was taken for a shortcode; `stats.unmapped` names it.
