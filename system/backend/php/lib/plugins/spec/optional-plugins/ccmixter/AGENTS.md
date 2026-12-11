# AGENTS.md (ccmixter)

## Purpose
Keyless appstore provider (CC Mixter) as a declarative pack.

## Rules
- Only keyless providers are packs; a provider that needs a key is a plugin with an x-hax-proxy (see optional-plugins/vimeo).
- The fragment follows @haxtheweb/appstore-spec; keep connection.url pointing at the public API.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/ccmixter`.
