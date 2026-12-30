# AGENTS.md (custom-code)

## Purpose
A site's own CSS and JavaScript, saved from a screen with a sandboxed preview and loaded on every page of that site, live and in static publish (https://github.com/haxtheweb/issues/issues/2845). Site scope only. Turning it on and saving both need a fresh sign-in check (spec/05, `reauthentication` in plugin.yaml, `x-hax-reauth: save` in config/openapi.yaml).

## Rules
- Nothing a person typed goes into a page's markup. The head gets one loader built from two booleans and an integer; the code is only ever in `custom-code/site.css` and `custom-code/site.js`.
- The loader always honors `?custom-code=off` (kept for the tab in sessionStorage, cleared by `?custom-code=on`). Never ship a change that can load the code past that switch: it is how an owner gets back in.
- Never add a second way to save. `customCodeSave` is the only write, and it keeps `x-hax-reauth: save`. No settings form, no entity, no import path.
- Never widen `enableScopes` past `site`, and never drop `reauthentication.enable`.
- The server checks text and size only (`MAX_BYTES`, no control characters, valid UTF-8). Syntax checks stay in the editor.
- The editor never evaluates a draft in the admin page. Drafts go to a `sandbox="allow-scripts"` frame as JSON data; the only `new Function` is inside that frame and it is never called.
- Node and PHP write the same bytes: the loader string, the file contents and the error texts (parity run).

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/custom-code`; front end: `node harness/check/frontend.mjs optional-plugins/custom-code`.

## Diagnose
- Not offered on a site: the deployment lacks the fresh sign-in check (HAXiam, or a server run without sign-in), so the plugin is unfit there. That is intended.
- Turned on by a Kit or import and still off: intended; an enable with no check is refused.
- Saved but pages look the same: the part is switched off or blank (its file is empty), or the tab has `?custom-code=off` set; open a page with `?custom-code=on`.
- Save answers 403 `REAUTH_REQUIRED`: the host page did not complete the check (cancelled, or a backend without `session/reauthenticate`).
- "Could not be checked here before saving": the admin page's policy allows no eval, so the sandbox could not read the script ahead of time. The save still goes through; the off switch is the way back.
