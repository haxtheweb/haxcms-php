# AGENTS.md (events)

## Purpose
Events and venues as entities in a public site store, the `event-schedule` block, iCalendar files, and schema.org Event data. Node and PHP behave the same (parity run) and write identical bytes.

## Layout
- `src/nodejs/index.js`, `src/php/Plugin.php`: the same logic twice. Change both together.
- `src/nodejs/import.js`, `src/php/EventsImport.php`: reading a `.csv` or `.ics` into rows. Pure, the same twice. What is here already, what to ask and what gets written is in the two files above (`review()`, `acceptImport()`).
- `frontend/dist/event-schedule.js`: the block (Lit, DDD block frame). It reads `events.json` beside the site's pages and never calls a route, so a static copy works.
- `config/`: entities, stores, routes, settings, the screen. `registries/webmcp/`: two tools that read, three that change something (tier 2: the person confirms each call).

## Rules
- `checked()` is the one place that says what an event or venue may be. It runs in the entity hooks, so every writer is held to it; routes add nothing of their own.
- Times are kept as UTC ISO date-times, all-day events as plain dates, both with the zone they are said in. Never store or compare a wall time.
- `ruleOf()` decides what a repeat rule may be and keeps one spelling: `FREQ`, `INTERVAL`, `BYDAY`, `UNTIL`; a `COUNT` becomes the last date. A rule always names the event's own first day. Refuse what can't be kept, never drop it quietly.
- Days are counted in the event's own zone, then each gets its hour there (`times()`), so a clock change never moves an event. Never add 24 hours to a UTC time.
- The files list each date as an event with its own id (`<uuid>-<YYYYMMDD>`), never as an `RRULE`: calendar apps differ on rules, exceptions and zones. `events.json` carries them as `times`, so the block counts nothing itself.
- A calendar address, once written, stays with its group or category (`feeds` store). Never give it to another name, never leave it stale: empty it.
- Every change to an event raises `sequence`; calendar apps ignore a change without it.
- A link to a page goes out only when a visitor can open the page (`pageLinks`).
- An import writes nothing before it is accepted, and never decides that two names are one: it asks. The file waits in a private store and is read again for every view, so the review always matches what is on the site now.
- An imported event's id is made from the id the file gives it, or from its title, day and group. Changing how it is made adds everyone's events a second time on their next import.
- The block draws a view's records when it is given `results`, and then never reads `events.json`. A record that is no event has no zone, so its day is the reader's.
- An import saves its venues, then its events, each list with `entities.saveMany`: one write of `events.json`'s store for each, however long the file is.
- An import is one bulk transaction, so what follows a saved event follows once.
- Everything from an event is text: escape it in iCalendar, never render it as HTML.
- Over MCP nobody confirms a call, so only `eventsAgentAdd`, `eventsAgentChange` and `eventsVenueCreate` write there. Never mark an operation `x-hax-mcp` that can cancel, delete or drop a date: `eventsUpdate` can, through `status`, `skip`, `cancelledOn` and `repeats`.
- Use `ctx.now()`, never the runtime clock.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/events` (Node, PHP and parity); element tests in `test/` from a checkout where `@haxtheweb/*`, `lit` and `@open-wc/testing` resolve (the webcomponents monorepo).

## Diagnose
- The block says events could not be loaded: `events.json` is not there. Save an event or rebuild the site's managed files; in a static copy, publish again.
- A subscribed calendar is behind: open the `.ics` address in a browser. If it is right there, the calendar app has not asked again yet.
- An import added an event twice: the file has no id column and its title, day or group changed since.
- "Apply your choice under Working on first": another event was chosen in the form but not loaded, so its values were not on screen.

## Upgrade notes
Repeating (0.2.0) added `repeats`, `skip` and `cancelledOn`; an event stored without them does not repeat, so nothing needs changing. A change to the stored fields needs an upgrade step in both runtimes.
