# AGENTS.md (quiz)

## Purpose
Quizzes as entities in a public site store, their answers and results in private ones, and a screen and block that extend the ones forms has. Node and PHP answer the same (parity run).

## Layout
- `src/nodejs/index.js`, `src/php/Plugin.php`: the same logic twice. Change both together.
- `frontend/dist/quiz-builder.js`: extends `FormsBuilder`. `frontend/dist/quiz-form.js`: extends `FormsForm`. Both load forms' file by its address on a site, `../../forms/assets/`.
- `registries/records/view/who-passed.yaml`: the view over the results. `views.source` offers every result, and each quiz's as a source of its own.

## Rules
- `checked()` is the one place that says what a quiz may be, and never lets an answer or a note through: they go to the `keys` store (`siteData`) only. The entity hooks run it on every writer.
- `quizShow` never says which answer is right, and gives no questions when the quiz can't be taken. `quizAnswer` says only what the quiz is set to show.
- The server grades. Never read a score, a name or an account from a request; the person is `ctx.visitor` (spec/05, Who is visiting).
- One record for each person and quiz. Never keep what someone answered.
- Attempts are counted inside the store's `update`, so two windows can't get one more than the limit.
- `version` goes up when what is graded changes. Results already kept stay as they are.
- `validDays` counts for passes already given: whether one ran out is worked out when it is read.
- Use `ctx.now()`, never the runtime clock.
- Words forms already has come from forms' lists; only new ones are in `locales/quiz.*.json`.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/quiz` (Node, PHP and parity); `node tests/check-locales.mjs --write` after changing any English, then translate what changed.

## Diagnose
- "This quiz is not ready yet": a question has no correct answer, often after the site was copied or a choice was reworded.
- Someone signed in is asked to sign in: the site does not know its visitors (`ctx.site.knowsVisitors`).
- The block draws nothing: forms is off, so its file can't be loaded.

## Upgrade notes
0.1.0 is the first version.
