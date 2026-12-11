# haxcms-plugins

[![Project Status: Active – The project has reached a stable, usable state and is being actively developed.](https://www.repostatus.org/badges/latest/active.svg)](https://www.repostatus.org/#active)
[![CI](https://github.com/haxtheweb/haxcms-plugins/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/haxtheweb/haxcms-plugins/actions/workflows/ci.yml?query=branch%3Amain)
[![OpenSSF Scorecard](https://api.securityscorecards.dev/projects/github.com/haxtheweb/haxcms-plugins/badge)](https://securityscorecards.dev/viewer/?uri=github.com/haxtheweb/haxcms-plugins)
[![License](https://img.shields.io/github/license/haxtheweb/haxcms-plugins)](https://github.com/haxtheweb/haxcms-plugins/blob/main/LICENSE.md)
[![Contributor Covenant](https://img.shields.io/badge/Contributor%20Covenant-2.1-4baaaa.svg)](https://github.com/haxtheweb/.github/blob/main/CODE_OF_CONDUCT.md)
[![Community Support](https://badgen.net/badge/support/community/cyan?icon=awesome)](https://github.com/haxtheweb/.github/blob/main/SUPPORT.md)
[![Discord](https://badgen.net/badge/icon/discord?icon=discord&label)](https://discord.gg/aCGxmRHEJP)
[![#HAXTheWeb](https://img.shields.io/badge/-HAXTheWeb-999999FF?style=flat&logo=data:image/svg%2bxml;base64,PHN2ZyBpZD0iZmVhMTExZTAtMjEwZC00Y2QwLWJhMWQtZGZmOTQyODc0Njg1IiBkYXRhLW5hbWU9IkxheWVyIDEiIHhtbG5zPSJodHRwOi8vd3d3LnczLm9yZy8yMDAwL3N2ZyIgdmlld0JveD0iMCAwIDE4NC40IDEzNS45NyI+PGRlZnM+PHN0eWxlPi5lMWJjMjAyNS0xODAwLTRkYzItODc4NS1jNDZlZDEwM2Y0OTJ7ZmlsbDojMjMxZjIwO308L3N0eWxlPjwvZGVmcz48cGF0aCBjbGFzcz0iZTFiYzIwMjUtMTgwMC00ZGMyLTg3ODUtYzQ2ZWQxMDNmNDkyIiBkPSJNNzguMDcsODMuNDVWNTVIODYuMnY4LjEzaDE2LjI2djQuMDdoNC4wN1Y4My40NUg5OC40VjY3LjE5SDg2LjJWODMuNDVaIi8+PHBvbHlnb24gcG9pbnRzPSIxNTMuMTMgNjMuNyAxNTMuMTMgNTEuMzkgMTQwLjU0IDUxLjM5IDE0MC41NCAzOS4wOSAxMjcuOTUgMzkuMDkgMTI3Ljk1IDI2Ljc5IDEwMi43OCAyNi43OSAxMDIuNzggMzkuMDkgMTE1LjM2IDM5LjA5IDExNS4zNiA1MS4zOSAxMjcuOTUgNTEuMzkgMTI3Ljk1IDYzLjcgMTQwLjU0IDYzLjcgMTQwLjU0IDc2IDEyNy4zNiA3NiAxMjcuMzYgODguMyAxMTQuNzggODguMyAxMTQuNzggMTAwLjYxIDEwMi4xOSAxMDAuNjEgMTAyLjE5IDExMi45MSAxMjcuMzYgMTEyLjkxIDEyNy4zNiAxMDAuNjEgMTM5Ljk1IDEwMC42MSAxMzkuOTUgODguMyAxNTIuNTQgODguMyAxNTIuNTQgNzYgMTY1LjcyIDc2IDE2NS43MiA2My43IDE1My4xMyA2My43Ii8+PHBvbHlnb24gcG9pbnRzPSIzMy4xMyA2My43IDMzLjEzIDUxLjM5IDQ1LjcyIDUxLjM5IDQ1LjcyIDM5LjA5IDU4LjMxIDM5LjA5IDU4LjMxIDI2Ljc5IDgzLjQ4IDI2Ljc5IDgzLjQ4IDM5LjA5IDcwLjg5IDM5LjA5IDcwLjg5IDUxLjM5IDU4LjMxIDUxLjM5IDU4LjMxIDYzLjcgNDUuNzIgNjMuNyA0NS43MiA3NiA1OC44OSA3NiA1OC44OSA4OC4zIDcxLjQ4IDg4LjMgNzEuNDggMTAwLjYxIDg0LjA3IDEwMC42MSA4NC4wNyAxMTIuOTEgNTguODkgMTEyLjkxIDU4Ljg5IDEwMC42MSA0Ni4zMSAxMDAuNjEgNDYuMzEgODguMyAzMy43MiA4OC4zIDMzLjcyIDc2IDIwLjU0IDc2IDIwLjU0IDYzLjcgMzMuMTMgNjMuNyIvPjwvc3ZnPg==)](https://haxtheweb.org/)

Specification, JSON Schema, validator, conformance cases and example plugins for the HAXcms plugin architecture.

The architecture decisions and their log live in https://github.com/haxtheweb/issues/issues/3176. This repository is where the contract takes concrete shape so it can be reviewed before it is integrated into haxcms-nodejs and haxcms-php.

| Path | What |
|---|---|
| `spec/` | the specification, a changelog with upgrade recipes, and the gap list |
| `schema/` | JSON Schemas (`plugin.yaml`, Merlin declarations, theme and element registry entries, stores, entities, prompts, test cases, hook contracts; appstore fragments use https://github.com/haxtheweb/appstore-spec), the hook contracts (`hook-contracts.json`, source of the spec/06 table), capabilities, categories and derived tags |
| `scripts/validate.mjs` | `hax-plugin-validate`: validates a plugin folder and its registries |
| `scripts/check-core-config.mjs` | checks a live HAXcms `coreConfig` folder against the schemas |
| `optional-plugins/` | plugins HAXcms ships that stay off until a site or administrator turns them on; each lands through its own pull request with its own tests (spec/03, spec/12) |
| `core-plugins/` | required plugins every HAXcms runs; none today |
| `conformance/reference/` | the comprehensive teaching `example`, `data-store`, `minimal-pack` |
| `skills/` | draft agent skills for building, auditing, upgrading and porting plugins |
| `scripts/gen-example-hooks.py`, `scripts/hook-table.mjs` | regenerate the example's hook stubs and the spec/06 table from the hook contracts |
| `harness/` | the reference harness: an in-memory implementation of the backend platform contract (spec/13) that runs plugins' executable cases in Node and PHP (`hax-plugin-test`) |
| `harness/check/` | `hax-plugin-check`: every check a plugin needs in one command (validator, cases, ESLint and PHPStan like haxcms-nodejs and haxcms-php, its web components in Chrome like webcomponents, and a live run in a real haxcms-nodejs); see [harness/check/README.md](harness/check/README.md) |
| `conformance/` | language-neutral cases every backend must pass, with fixture plugins; `node conformance/run.mjs` runs the executable ones |
| `tests/` | fixtures and the checks `npm test` runs, including each example's own tests and the Node/PHP parity run |

Work lands here through pull requests for review; nothing is merged without maintainer approval.
