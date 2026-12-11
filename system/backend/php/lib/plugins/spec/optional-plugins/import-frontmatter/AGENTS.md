# AGENTS.md (import-frontmatter)

## Purpose
Turn page front matter and site configuration text (YAML, TOML, JSON) into data for site importers, through the
contract this plugin defines and implements (import-frontmatter.data: split, parse).

## Rules
- Text in, data out. No ctx.fetch, no storage, no files. Never evaluate anything from the text.
- Scalars are typed by one rule (typeOf in both runtimes, see README "The shape of data"): plain booleans and decimal
  numbers are typed, YAML null and ~ are null, everything else stays a string. A whole float becomes an int and a
  number that is not exact stays text (or null, for a JSON float past 2^53), so PHP and JavaScript print the same.
  Never type a key, a quoted value or a date.
- Node and PHP must return identical results. Empty maps and empty lists cannot be told apart in PHP: importers must
  treat an empty value as either.
- Never set a key named `__proto__`.
- Be forgiving: a line that cannot be read is skipped; split never fails, it returns format none.
- Nothing here knows a generator: no key names, no defaults. That belongs to the importer.
- A change to the output shape is a change to config/contracts.yaml and to every importer that depends on this
  plugin (search for `import-frontmatter.data`).

## Build, test, validate
`node scripts/validate.mjs optional-plugins/import-frontmatter`; `node harness/run-cases.mjs optional-plugins/import-frontmatter`;
`node harness/check/run.mjs optional-plugins/import-frontmatter`. All fixtures are inline text.

## Diagnose
- `format: none` for a page that has front matter: the opening line has text after the marker, the closing `---` or
  `+++` line is missing, or the file starts with a blank line.
- A TOML key is missing: its line was not readable (an unquoted string value, an unclosed quote) and was skipped.
- A YAML list item is split in two: it is quoted and holds a comma inside `[...]`; write it as a block list.
- A value compares unequal to `"true"` or `"10"`: plain booleans and numbers are typed; read them through the
  importer's `scalarText` (or compare with `true` and `10`). A quoted `"10"` stays text.
