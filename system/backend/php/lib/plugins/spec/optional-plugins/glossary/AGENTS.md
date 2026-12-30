# AGENTS.md (glossary)

## Purpose
Glossary entity, duplicate guard and in-page definitions through core's `vocab-term`. Node and PHP behave the same (parity run).

## Rules
- Definitions are text: escape them in attributes and render with textContent.
- Only wrap a term's first appearance per page.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/glossary`.

## Diagnose
- A term is not explained: you are signed in (only visitors see plugin content), or it only appears inside a link, heading or code, or an earlier alias already used that definition.
