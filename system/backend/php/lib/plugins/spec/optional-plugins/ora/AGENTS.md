# AGENTS.md (ora)

## Rules
- A call without `fresh` never touches the network. Only a person asking for a check does.
- Never give a site in a folder its host's score.
- Only `ora.ai` (`egress`). Results go to the `last` store, never into `site.json`.
- Both runtimes answer the same object. `reason` is one of `not-checked`, `no-address`, `whole-host`, `rate-limited`, `failed`, so a screen can say it in the reader's language.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/ora`.

## Diagnose
- The card has no score: the plugin is off, the site is in a folder, or nobody has pressed Check now for this address.
- `failed`: the log has what ora.ai answered.
