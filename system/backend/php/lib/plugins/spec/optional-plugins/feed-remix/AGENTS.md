# AGENTS.md (feed-remix)

## Purpose
Posts from RSS and Atom feeds as a source for the views plugin (`views.source`), and one view that comes with it. The first plugin to ship a view of another plugin's entity.

## Layout
- `src/nodejs/feed.js`, `src/php/FeedRemixReader.php`: reading a feed. Pure, the same twice.
- `src/nodejs/index.js`, `src/php/Plugin.php`: settings, fetching, keeping, the source and the screen. Change both together.
- `registries/records/view/feed-remix.yaml`: the shipped view. Its `uuid` never changes.

## Rules
- Fetch only addresses from the `feeds` setting (`egress: [{ setting: feeds }]`). Never one from a request.
- `tree()` defines and expands no entities, fetches nothing a document names, and only moves forward. Keep it so: no XML library, no regular expression over a whole document.
- Everything from a feed is text: `plain()` for words, `web()` for addresses (http and https only).
- The store is `siteData`: other people's writing is not published with the site's own files. A static copy carries only what a page's view lists.
- A feed is marked as checked before it is fetched, so a crowd asks once and a feed that is down is not hammered. An error keeps the last good posts.
- No fetching when `live` is not set: that call comes from writing files, inside a page save.
- Use `ctx.now()`, never the runtime clock.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/feed-remix` (Node, PHP and parity).

## Diagnose
- The screen's State column says what is wrong with a feed; the log has the address and the network's own message.
- "There is no RSS or Atom feed at this address": it is a web page. Look in its source for `rel="alternate"`.

## Upgrade notes
0.1.0 is the first version.
