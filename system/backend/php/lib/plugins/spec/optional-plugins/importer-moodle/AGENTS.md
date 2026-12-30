# AGENTS.md (importer-moodle)

## Purpose
Moodle course backup (.mbz) to JSON Outline Schema items via import.platform.

## Rules
- Return { title, items, files?, site?, stats } or { error }; never throw.
- Node and PHP give identical results. Whitespace in PHP content patterns goes through `re()`, which makes `\s` the space JavaScript's is.
- Never read what a backup holds about people: `MATCH` opens only the files the course is in, `PEOPLE` names the elements skipped in those, `AREAS` the file areas that are the course's own. A new activity type needs all three looked at.
- Never publish what was hidden or had a condition on it.
- One `archive.read` for everything: a gzipped backup is read from its start each time.
- No XML library: the scanner takes no document type and no entities but XML's own and numbers.
- Lookups by names from the file are made with `lookup()`, never `{}`.
- Fixtures are synthetic: change `tests/fixtures/make.mjs` and run it. A real backup holds names, email addresses and students' work; never commit one.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/importer-moodle` (add `--runtime php`). Moodle's own test backups, from 2.6 on, are in its source (https://github.com/moodle/moodle, `*.mbz`; GPL, so none is kept here). The format is defined there by `public/backup/moodle2/` and each `public/mod/*/backup/moodle2/`.

## Diagnose
- "not a Moodle backup": a zip of something else, or a Common Cartridge (`.imscc`), which `importer-cartridge` reads.
- "damaged or cut short": the download stopped early.
- A quiz has fewer questions than in Moodle: `stats.questions` says which were random with no match, or missing from the backup.
- A page is unpublished: it, its section or a chapter was hidden, or had a condition.
- An image is missing: the backup was made without files, or it is on another site.
