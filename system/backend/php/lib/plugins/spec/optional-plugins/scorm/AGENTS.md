# AGENTS.md (scorm)

## Purpose
Unpack a one-lesson SCORM package into the site and play it in a frame of its own origin. Node and PHP behave the same (parity run) and write identical bytes.

## Layout
- `src/nodejs/index.js`, `src/php/Plugin.php`: the same logic twice. Change both together.
- `data/hax-scorm-api.js`: the SCORM run-time API. Copied into every package and loaded first by each of its pages. A plain script: no imports, nothing newer than the browsers HAX supports.
- `frontend/dist/scorm-player.js`: the block. `frontend/dist/add-course-program.js`: the Merlin program.
- `tests/fixtures/make.py` writes the test packages. Fixtures are synthetic; never commit a real course.

## Rules
- Never add `allow-same-origin` to the frame, and never serve a package any other way than core's `unpacked` route. With either, a course could use the site as whoever is signed in.
- The API gets what the learner did through the frame's `name`: SCORM calls answer at once, so it has to be there before the course's first script. A browser reads the name as the frame is made, so the template draws it; setting it later does nothing.
- Everything in a message from the frame is untrusted: check the source, keep only the types `_heard()` names, render as text.
- Pages are changed as bytes. Do not decode them: a course may be in any encoding.
- A package that cannot be played is refused with a sentence the author can act on. Do not add one half.
- State is kept under the package id and a hash of its manifest. Keep both, or a new version resumes from data it cannot read.
- What learners do stays in their browser. Syncing it is general work for every block, not this plugin's.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/scorm` (Node, PHP and parity); `node --test optional-plugins/scorm/tests/nodejs/` (the API); element tests in `test/` from a checkout where `@haxtheweb/*`, `lit` and `@open-wc/testing` resolve, with symlinks preserved.

## Diagnose
- "This course is not available": the plugin is off for the site, or the package was removed. Open `x/api/v1/plugins/scorm/unpacked/<course>/hax-scorm.json`.
- "This web server does not let courses run": the host sends `.html` under `files/` as a download, or with a `sandbox` policy that has no `allow-scripts`.
- The course says it cannot find an LMS: look in the frame for `window.API` or `window.API_1484_11`. Neither there: the page was not given `hax-scorm-api.js` (its `<head>` is written by a script, or it is UTF-16). There: it looks in `window.top`, which cannot be replaced.
- A blank course with "Blocked a frame" in the console: it reaches between its own frames (README, Known limits).

## Upgrade notes
Packages keep the copy of `hax-scorm-api.js` they were unpacked with. A change to how it and the player talk needs an upgrade step in both runtimes that writes it into every package again (`contents` lists them).
