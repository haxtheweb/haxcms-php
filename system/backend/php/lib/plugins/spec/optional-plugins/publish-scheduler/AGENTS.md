# AGENTS.md (publish-scheduler)

## Purpose
Timed publish and unpublish of pages.

## Rules
- Write only your own namespace in page metadata.
- Compare times with ctx.now(), never the runtime clock.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/publish-scheduler`.

## Diagnose
- A page did not publish: has anyone opened a page since its time (render.before applies it), and is the **Time zone** setting the one the time was typed in?
