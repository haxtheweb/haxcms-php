# Import front matter (YAML, TOML, JSON) (core, hidden)

The one place site importers turn a page's front matter and a site's configuration file into data. Static site generators write both in YAML, TOML or JSON, and often let a site mix them; an importer should not care which. This plugin defines and implements the contract `import-frontmatter.data`; an importer lists `import-frontmatter` in `dependencies` and calls it through the platform. Part of https://github.com/haxtheweb/issues/issues/3364.

**Why a plugin and not code inside each importer:** Each static site generator writes front matter and configuration, in YAML, and for Hugo also TOML and JSON. All four (`importer-astro`, `importer-grav`, `importer-hugo`, `importer-jekyll`) read through this plugin. With the readers here, an importer holds only what is particular to its generator, and every importer sees the same shape. It reads text it is handed and nothing else: no network, no files, no storage.

## The contract

`ctx.contracts.call("import-frontmatter.data", "split", input)`

- Input: `{ text }` for one page, or `{ texts: [..] }` for many pages in one call.
- Output: `{ format, data, body }`, or `{ results: [{ format, data, body }, ..] }` for `texts`, in the order given.
  - `format`: `yaml` (front matter between `---` lines), `toml` (between `+++` lines), `json` (a JSON object at the very top), or `none`.
  - `data`: the front matter. Empty when there is none.
  - `body`: the text after the front matter, with LF line ends and no byte order mark. A page with no front matter is all body.

`ctx.contracts.call("import-frontmatter.data", "parse", input)`

- Input: `{ format: yaml | toml | json, text }`: a whole configuration text (`hugo.toml`, `_config.yml`, `config.json`).
- Output: `{ data }` or `{ error }`.

## The shape of `data`

Every map is a map and every list is a list. Scalars are typed by one rule for all three formats and both runtimes:

- A plain (unquoted) `true` or `false` is a boolean (YAML also takes `True` and `TRUE`). `draft: true` and `draft = true` are `true`.
- A plain decimal number is a number: `weight: 10` is `10`, `ratio: 1.50` is `1.5`, and `3.0` is the integer `3`. TOML's `1_000` is `1000`.
- YAML's `null` and `~`, and an empty value, are `null`.
- **Everything else is a string**: quoted values (`"10"`), dates (`2026-03-09T14:30:00+02:00`), numbers with a leading zero (`007`), hex and octal (`0x1F`), `inf`, `nan` and YAML 1.1 words like `yes`.
- A whole number too large to be exact in JavaScript (past 2^53) stays a string of its digits. In JSON, a number written with a fraction or exponent that is past 2^53 (`9007199254740993.0`, `1e400`) is `null`, since PHP cannot recover its digits.

An importer that only wants text reads values through a helper that turns a boolean or number back into the text it was written with (`scalarText` in each importer: `true` is `"true"`, `10` is `"10"`), so `title: 2024` and `tags: [2024]` are kept.

## What is read

- **YAML:** block maps and lists, quoted and plain scalars, `[a, b]` lists, `|` and `>` text, comments. Not read: anchors and aliases, flow maps (`{a: 1}`), multi-document files, tags. A quoted list item that holds a comma splits at the comma.
- **TOML:** tables, arrays of tables, dotted and quoted keys, basic and literal strings, multi-line strings, arrays over several lines, inline tables, comments. Numbers, booleans and dates are kept as written. A line that is not TOML is skipped and the rest still reads.
- **JSON:** an object; a list or a scalar at the top is not front matter.

## What it implements

Contract `import-frontmatter.data`, operations `split` and `parse`, which it also defines (`config/contracts.yaml`). Each has an `Implements contract import-frontmatter.data, operation ...` docblock directly above it in `src/nodejs` and `src/php`. The generated table other plugins carry lists core contracts only (spec/GAPS.md, 2a), so this section is written by hand.
