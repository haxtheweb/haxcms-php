# AGENTS.md (compare-sites)

## Purpose
A read-only screen in the workbench that compares similar sites and suggests which is canonical (https://github.com/haxtheweb/issues/issues/1210). One operation, `compareSitesScreen`, no stores and no settings.

## Rules
- It never writes. Everything it knows comes from `ctx.sites` (spec/13 section 4a), which holds only what the person asking can open; never widen that or keep any of it.
- Sites are keyed by name. Ids repeat between copies made by hand.
- The suggestion always gives its reasons and names no site when its two signals disagree. A site's own created and updated dates, and its domain, are never signals.
- Page HTML goes out only as the `compare` block's `source`, which the workbench draws as text.
- Node and PHP output must stay identical. The logic is in `src/nodejs/compare.js` and the private methods of `src/php/Plugin.php`; change both together.

## Build, test, validate
`node scripts/validate.mjs optional-plugins/compare-sites`; `node harness/run-cases.mjs optional-plugins/compare-sites` (Node, PHP and parity); `node tests/check-admin-screens.mjs`.

## Diagnose
- A site is missing from the picker: the person cannot open it, or the backend's `openableSites` leaves it out.
- Every page shows as changed: check each site's `path` and `url` are the ones its pages use, since `comparable` strips only those.
- A page shows as removed and added: its address, id and title all differ between the two sites.
