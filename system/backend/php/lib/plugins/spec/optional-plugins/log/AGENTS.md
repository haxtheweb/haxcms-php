# AGENTS.md (log)

## Purpose
The deployment's log: receives every entry core and plugins write (through `log.sink`), keeps the newest `maxEntries`, and serves the log's screen in the workbench (`logScreen`) with paging, filters, export and delete. With `traces` on it also keeps the trace of each transaction (spec/13 7b), capped at `maxTraces`, in its own `traces` store.

## Rules
- Never names another plugin; it receives entries through log.sink only, and core never names it.
- Traces are stored as core hands them over; the plugin never adds request data to them.
- Server-side entries only. It stores what it is handed and nothing else; core keeps secrets, tokens, bodies and page content out of entries (spec/13 section 7a).
- Rotation drops oldest first and never more than maxEntries remain. Ids only grow (`next`), so a delete never reuses one.
- Every screen string is plain text; the workbench never renders it as HTML.
- CSV exports prefix cells starting with = + - @ tab or carriage return with an apostrophe, so a spreadsheet does not run them as formulas.
- Node and PHP output must stay byte-identical (null, not omitted; JSON re-indented to two spaces in PHP). The logic is in `src/nodejs/log.js` and the private methods of `src/php/Plugin.php`; change both together.

## Build, test, validate
`node scripts/validate.mjs optional-plugins/log`; `node harness/run-cases.mjs optional-plugins/log` (Node, PHP and parity); `node tests/check-admin-screens.mjs`.

## Diagnose
- Entries missing: check the plugin is enabled at system scope, the level setting (warnings and errors by default), and that core calls the log (spec/13 section 7a).
- Traces missing: check the `traces` setting is on; the subscription names it (`traceSetting: traces`), so with it off core records nothing. A site-tier copy gets no trace (`hook.trace` under `limited`).
- Log grows without bound: check maxEntries, then wait for the monthly `rotate` job, which trims what was kept before (spec/06, Scheduled jobs).
