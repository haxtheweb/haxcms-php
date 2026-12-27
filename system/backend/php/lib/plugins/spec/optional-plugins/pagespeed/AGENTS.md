# AGENTS.md (pagespeed)

## Rules
- The API key never appears in an address, an answer or a log. It is sent as `X-Goog-Api-Key`.
- A call without `fresh` never touches the network. Only a person asking for a check does.
- Only `www.googleapis.com` (`egress`). Results go to the `last` store, never into `site.json`.
- Both runtimes answer the same object. `reason` is one of `not-checked`, `no-address`, `key`, `rate-limited`, `unreachable`, `failed`, so a screen can say it in the reader's language.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/pagespeed`.

## Diagnose
- Inactive: no API key.
- `key`: Google refused it. The PageSpeed Insights API is not turned on in that project, or the key is limited to websites.
- `failed`: Google could not be reached, or took longer than 55 seconds; the log says which.
