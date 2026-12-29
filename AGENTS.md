# AGENTS.md

This file provides comprehensive instructions for AI coding agents working within the HAX ecosystem. HAX (Headless Authoring eXperience) is a comprehensive web development ecosystem that enables rapid creation of accessible, performant web components and static sites. Follow these guidelines to set up, develop, test, and contribute effectively to HAX projects.

## Ecosystem context (maintained in PRAW)

Shared HAX ecosystem guidance (repo map, pillars, rules, scoped rules, skills) lives in one place,
https://github.com/haxtheweb/praw, and is read from there instead of being copied into each repo:

- Always-on rules and ecosystem index: <https://github.com/haxtheweb/praw/blob/main/WARP.md>
- Rule registry, by Rule ID: <https://github.com/haxtheweb/praw/blob/main/RULES.md>
- Scoped rules: [webcomponents](https://github.com/haxtheweb/praw/blob/main/webcomponents/WARP.md), [HAXcms backends](https://github.com/haxtheweb/praw/blob/main/haxcms/WARP.md), [DDD design system](https://github.com/haxtheweb/praw/blob/main/design-system/WARP.md)
- What HAX is, pillars, and the repo map: <https://github.com/haxtheweb/praw/blob/main/what-is-hax.md>
- Workflow skills: <https://github.com/haxtheweb/praw/tree/main/skills>; interface skills: <https://github.com/haxtheweb/create/tree/main/src/skills>
- Machine-readable index: <https://raw.githubusercontent.com/haxtheweb/praw/main/llms.txt>
- Decision records (each decision, why, and the options rejected): <https://github.com/haxtheweb/praw/blob/main/KNOWLEDGE.md>. This backend implements the [HAXcms records](https://github.com/haxtheweb/praw/blob/main/KNOWLEDGE.md#haxcms) (page locks, the canonical slug rule, the trash folder, what the page body may hold, the site menu depth cap) the same as haxcms-nodejs, and the [evergreen support policy](https://github.com/haxtheweb/praw/blob/main/KNOWLEDGE.md#strategic-direction--adoption); read them before changing that behavior
- Work queue: <https://github.com/haxtheweb/issues> (`gh issue list --repo haxtheweb/issues`)
- CLI options: `hax help`, `hax <command> --help`, or `man hax`

## Development Environment Setup

### Issue Management
Before starting any work, check the unified issue queue:
- All HAX ecosystem issues are tracked at `haxtheweb/issues`
- Use GitHub CLI to check issues: `gh issue list`
- Reference existing issues when making contributions

## Setup Commands

- **Install HAX CLI globally**:
  ```bash
  npm install @haxtheweb/create --global
  ```
- **Install project dependencies** (run from the project root):
  ```bash
  npm install
  ```
- **Start interactive CLI** (for web components or HAXsites):
  ```bash
  hax start
  ```
  - Launches an interactive CLI with ASCII art (via Clack).
- **Start development server** (for HAXsites):
  ```bash
  hax serve
  ```
  - Launches the site in development mode at `http://localhost`.
- **Create a new web component**:
  ```bash
  hax webcomponent my-element --y
  ```
  - Creates a LitElement-based web component with DDD design system and i18n support.
  - In a monorepo, places the component in the correct location and inherits settings.
- **Create a new HAXsite**:
  ```bash
  hax site mysite --y
  ```
  - Generates a HAXcms-based static site with templated files.
- **Update HAX CLI**:
  ```bash
  hax update
  ```
- **Alternative usage** (one-time execution without global install):
  ```bash
  npx @haxtheweb/create
  ```
  or
  ```bash
  npm init @haxtheweb
  ```
- **Windows-specific setup**:
  - If issues occur, set a custom npm cache path:
    ```bash
    npm config set cache C:\tmp\nodejs\npm-cache --global
    ```
  - For PowerShell, check execution policy to allow scripts:
    ```bash
    Get-ExecutionPolicy
    ```
    Adjust if needed using `Set-ExecutionPolicy` (see [Microsoft documentation](https://learn.microsoft.com/en-us/powershell/module/microsoft.powershell.security/set-executionpolicy?view=powershell-7.4)).

## Build System & Testing

The PHP backend lives in `system/backend/php`. The web component build tooling described elsewhere in the ecosystem does not apply to this repo.

### Testing Instructions

- **PHPUnit** (unit and route tests in `system/backend/php/tests`):
  ```bash
  cd system/backend/php && composer install && ./vendor/bin/phpunit
  ```
  - `yarn test` runs the PHPUnit step once dependencies are installed.
  - CI runs the same on PHP 8.3, 8.4, 8.5 and 8.6 (`.github/workflows/tests.yml`). To check a version locally, run it with that binary, e.g. `php8.5 vendor/bin/phpunit`.
- **Fault-injection tests** (`tests/Unit/FaultInjection*Test.php`, part of the PHPUnit run above, blocking): saveOutline and the other critical writes (page content, create/delete page, site settings, upload) run through the real site-route handlers while `tests/Unit/FaultInjectionFileWrapper.php` makes chosen filesystem calls fail (full disk, permission denied, a write that stops part-way, slow IO). No production code changes are needed: the wrapper replaces PHP's `file://` stream wrapper for the duration of one request. The invariant: a failed write answers with a displayable non-2xx ApiError envelope, leaves the data on disk as it was, leaves no orphaned page folder, and the next request is served. Scenario IDs (`FI-OUT-*`, `FI-PAY-*`, `FI-NODE-*`, `FI-SITE-*`, `FI-UP-*`, `FI-HTTP-*`, `FI-SET-*`) match the haxcms-nodejs fault-injection tests (`FI-SET-*` lives in `OperationsSettingsTest.php`; `FI-HTTP-02`, a request body PHP could not read in full, is PHP only).
  ```bash
  cd system/backend/php && ./vendor/bin/phpunit --display-skipped --filter FaultInjection
  ```
  - The write invariants behind them, kept the same in haxcms-nodejs: every `site.json` write is atomic (a temp file in the same directory, flushed and renamed over it: `JSONOutlineSchema::writeFileAtomic`), so a failed write leaves the previous file and throws; an outline that cannot be encoded as JSON throws too and writes nothing (never a silent no-op); a `site.json` that does not parse to an outline is refused on load, never treated as an empty outline; an invalid outline payload (items that are not objects, an item without an id, a new page id sent twice, a parent cycle) is rejected with a 400 before anything is written; a page folder exists only for a page `site.json` lists (a request removes the folders it created when the write that would list them fails); a Throwable inside any API route answers the 500 ApiError envelope (`SiteRouteUtils::invokeRouteHandler`). A request body PHP could not read in full (over 16 KiB it is kept in a temporary file; a full disk or unwritable temp folder cuts it short silently) is answered with that same 500 envelope before the route runs, never passed on as a shorter body. Listing themes or skeletons never fails because the enabled-map housekeeping save under `_config/settings/` failed: the list is answered from memory and the failure is logged. saveOutline is checkpointed, not atomic as a whole: the structure is written once, then a failure in the content or delete phase leaves it saved.
  - A check PHP does not pass yet runs inside `knownBug()` and shows as skipped with `KNOWN BUG: <scenario> ...`. When a fix makes it pass, remove the `knownBug()` wrapper so it stays fixed. A new scenario uses the same ID in both backends.
- **Fuzz** (`tests/Unit/BlockOperationsFuzzTest.php`, the PHP twin of haxcms-nodejs `test/unit/block-operations-fuzz.test.cjs`): part of every PHPUnit run with the fixed seed 3270, so a red PR run means the change broke it. It follows the ecosystem fuzz convention (https://github.com/haxtheweb/issues/issues/3272): `HAX_FUZZ_SEED` (integer or `random`), `HAX_FUZZ_RUNS` (generated pages), `HAX_FUZZ_PATH` (replay one page); `BLOCK_FUZZ_SEED` / `BLOCK_FUZZ_ITERATIONS` still work. A failure prints a fast-check style `{ seed, path }` report and the replay command. `yarn test:fuzz` hunts with a random seed and 2000 pages. `fuzz-nightly.yml` runs that nightly on PHP 8.3 (masterminds/html5) and 8.5 (`Dom\HTMLDocument`) through `scripts/fuzz-nightly.mjs`, the script create, haxcms-nodejs and webcomponents use: it records the seed, replays a failure to confirm it, and (with the `HAX_ISSUES_TOKEN` secret) files one `[fuzz] haxcms-php: <property>` issue in haxtheweb/issues. Replay from `system/backend/php`:
  ```bash
  HAX_FUZZ_SEED=<seed> HAX_FUZZ_RUNS=2000 HAX_FUZZ_PATH=<page> vendor/bin/phpunit --filter BlockOperationsFuzzTest
  ```
  When a hunt finds something, fix it and add the page to `tests/fixtures/block-operations-vectors.json` so the default run guards it.
- **Mutation testing** (report-only, weekly in `mutation-testing.yml`): Infection mutates the site.json / page write helpers saveOutline uses (`JSONOutlineSchema`, `JSONOutlineSchemaItem`) and reruns the `saveOutline` testsuite in `phpunit.xml`. A surviving mutant is a gap in the saveOutline tests. Needs PCOV or Xdebug:
  ```bash
  npm run test:mutation
  ```
  The pinned, checksum-verified `infection.phar` is downloaded by `scripts/infection.sh`, so it is not a Composer dependency.
- **E2E UI workflows** (headless browser):
  ```bash
  npm run test:e2e
  ```
  - `npm run test:e2e:update` regenerates screenshot baselines after an intentional UI change. Details: `test/e2e/README.md`.
- **Plugin platform (haxtheweb/issues#3356)**: `system/backend/php/lib/plugins/` is a native PHP implementation of the plugin spec's backend contract (https://github.com/haxtheweb/haxcms-plugins, spec/13), ported from the spec's reference engine that haxcms-nodejs runs. Keep the two in step: a behavior change goes into the spec's reference engine, haxcms-nodejs and here in the same round. `HAXCMS_PLUGINS=off` turns it off.
  - **The spec this backend carries** is `system/backend/php/lib/plugins/spec/`, a copy of haxcms-plugins made by the ubiquity release (`scripts/contract-copy.mjs` there; haxtheweb/issues#3450). Never edit it by hand: `plugin-spec-copy.yml` fails a PR whose copy differs from haxcms-plugins at the commit its `CONTRACT.json` names. Change the spec in haxcms-plugins, then copy again. PHPUnit uses the copy; the spec's Node runners need its npm dependencies, so point them at a haxcms-plugins checkout:
  ```bash
  cd system/backend/php && ./vendor/bin/phpunit --filter PluginPlatform                       # on the copy
  HAXCMS_PLUGIN_SPEC_DIR=../haxcms-plugins yarn test:plugins   # conformance + every plugin's cases + parity with the reference engine
  ```
  The parity step compares every case's output with the reference engine running the same PHP plugin code; a difference is a bug in one engine or a gap in the spec, never something to paper over here.
- **Server load report and gate** (`.github/workflows/server-load.yml`, on PRs that touch `system/backend/php`, `scripts/docker` or `.ddev`): measures the PR's base, head and base again on the DDEV project (PHP-FPM, with the opcache and APCu settings in `.ddev/php/`, copies of `scripts/docker/`) with haxcms-nodejs's `test/perf/server.cjs` (page landings, signed-in reads, page saves, a concurrent-save check). One PR comment, updated on each push, gives each scenario a verdict (within noise, faster, slower); the job fails when the head sustains under 70% of the base's requests a second or fails the concurrent-save check. PHP rebuilds everything per request, so anything read or built per request belongs behind a cache (`OpenApiSpecCache` for parsed YAML). Run it by hand from the Actions tab to compare a branch with a tag (default `v26.12.0`). To compare a real server's PHP-FPM, opcache, APCu and pool settings with what HAXcms ships, run `sudo bash scripts/perf-check.sh` on it (read-only); `sudo bash scripts/haxcms-tune.sh` applies them (only raises settings, sizes the FPM pool from the machine's CPUs and RAM, and is what the Ubuntu installers run). Locally: start the project (`ddev start`), then from a haxcms-nodejs checkout `HAXCMS_PERF_PASSWORD=admin npm run perf:server -- --base-url http://haxcms.ddev.site --sites-dir sites`.
- API changes must be mirrored in `haxcms-nodejs`. See the `hax-backend-dev` and `hax-testing` skills: <https://github.com/haxtheweb/praw/tree/main/skills>.

## Pull Request Instructions

- **PR Title Format**: `[<project_name>] <Descriptive Title>`
  - Example: `[my-element] Add dynamic property binding`
- **Pre-commit checks**:
  - Run PHPUnit from `system/backend/php` (`composer install`, then `yarn test`) after your last edit and fix every failure. Add or extend a test in `tests/Unit` for any behavior you change.
  - This repo has no `precheck` script. If the change is mirrored in `haxcms-nodejs`, run `npm run precheck` there too: its Prettier check also covers new test files, which ESLint skips.
  - In the PR description, say which checks you ran.
  - Run `npm test` to ensure all tests pass.
  - Run `npm run lint:php` (PHPStan) to check the PHP.
  - Run `hax audit` for web components to confirm DDD compliance.
- **Commit Guidelines**:
  - Use clear, descriptive commit messages (e.g., "Add i18n support to my-element").
  - Include relevant changes to tests or documentation.
- **HAXsite PRs**:
  - Test locally with `hax serve` to verify page rendering.
  - Ensure new pages or content updates align with `site.json` and JSON Outline Schema.

## Security Considerations

- **Security Audits**: For recurring security audits of this repo, start with `SECURITY-AUDIT.md` — it defines the read order, scope, commands, regression guards, and reporting convention
- **Dependencies**: Keep dependencies updated before running `npm install`
- **Sensitive Data**: Avoid committing API keys or sensitive data to `package.json`, `site.json`, or public files
- **Site Imports**: Validate source URLs when using `--import-site` to prevent malicious content
- **File Permissions**: Ensure scripts have correct execution permissions (`chmod +x script.sh`)
- **Component Security**: Sanitize user inputs in custom components
- **Schema Validation**: Validate against JSON schemas before processing content
- **Library Security**: Only import from trusted, well-maintained JavaScript distributions

## Troubleshooting Common Issues

### Build Failures
- **Missing custom-elements.json**: Run `yarn run build` from component root
- **DDD Audit Failures**: Check `.dddignore` and fix CSS token usage
- **Lerna Issues**: Run `lerna clean && lerna bootstrap`

### Development Environment
- **CLI Not Found**: Ensure `@haxtheweb/create` is globally installed
- **Permission Errors**: Check file permissions and ownership

### Component Issues
- **Theme Not Loading**: Verify HAXCMSLitElement inheritance and build process
- **DDD Tokens Missing**: Import DDD properly and use CSS custom properties
- **HAX Integration**: Ensure `haxProperties` are defined correctly
- **Library Import Errors**: Verify you're importing JavaScript distributions, not TypeScript sources

### Performance Issues
- **Slow Loading**: Check for unnecessary dependencies or large imports
- **Bundle Size**: HAX's unbundled approach should keep individual files small
- **Memory Usage**: Monitor component lifecycle and cleanup

---

*This AGENTS.md file is maintained across all HAX ecosystem repositories to ensure consistent development experience regardless of entry point.*

## Community & Support

- **HAX Community**: Run `hax party` for involvement opportunities
- **Discord**: https://discord.gg/aCGxmRHEJP
- **Issue Reporting**: Use `haxtheweb/issues` or GitHub interface
- **Merlin Integration**: Use "Issue" command in HAX spaces for automated reporting
- **Documentation**: Run `man hax` (Linux/macOS) for comprehensive CLI docs
- **Educational Resources**: Complete documentation at https://haxtheweb.org/
