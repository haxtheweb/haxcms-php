# AGENTS.md (youtube)

## Rules
- The API key never appears in a response, the appstore payload or a log.
- Only `www.googleapis.com` (`egress`).
- `videos` asks only for ids, length and captions (`fields`). Reports calls it when someone asks, never on its own.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/youtube`.

## Diagnose
- No YouTube in the editor: no key set (plugin inactive).
- Search or videos returns 502: Google could not be reached or rejected the key; the log has the reason.
