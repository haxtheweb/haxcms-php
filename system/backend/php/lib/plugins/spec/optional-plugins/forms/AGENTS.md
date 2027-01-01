# AGENTS.md (forms)

## Purpose
Forms as entities in a public site store, submissions in a private one, the screen that builds and reads them, and the block that shows a form. Node and PHP answer the same (parity run).

## Layout
- `src/nodejs/index.js`, `src/php/Plugin.php`: the same logic twice. Change both together.
- `frontend/dist/forms-builder.js`: the screen (spec/07 7.1a, A screen of its own). It reaches the server only through `pluginHost` and previews with `forms-form`.
- `frontend/dist/logic.js`: pages, conditions and formulas. The block, the builder and the Node backend import it; `Plugin.php` has the same in PHP (`walk`, `holds`, `reckon`).
- `frontend/dist/forms-form.js`: the block. `frontend/dist/check.js`: the browser's half of the quiet check.
- `registries/records/form/`: the forms that come with the plugin. `registries/records/view/submissions.yaml`: the view over what was sent.
- `config/hooks.yaml`: `forms.before.submit` and `forms.after.submit`.

## Rules
- `checked()` is the one place that says what a form may be. It runs in the entity hooks and on every shipped form, so no writer gets around it.
- What people sent goes to the `submissions` store (`siteData`) and nowhere else: not the site's folder, not a managed file, not a log. `views.source` marks it `private: true`.
- `formsShow` is what a visitor gets. Never add counts, settings or anything about submissions to it.
- A question's `name` (`f1`, `f2`…) is never changed or given to another question. One taken off goes to `retired`, so old answers still say what was asked.
- A condition or formula names only entries above it, which `checked()` holds to. So one pass down the form (`walk`) settles what is shown; there are no loops to find.
- An answer to a question that was not shown is dropped on the server, and a calculation is worked out there, whatever was sent.
- A formula is read by the grammar in `logic.js` and `reckon()`. Never hand one to `eval`, `Function` or anything like them. Change both grammars together, and round with `rounded()`, not `round()` or `toFixed()`: PHP versions differ.
- A `step` starts a page and is not a question: it is never in `questions()`, `retired` or a submission.
- The server checks every answer again. The block's own checks only save people a trip.
- `formsSubmit` keeps what the form asks for and nothing about the request. An anonymous form drops a name and email address even when they are sent, and never keeps `ctx.visitor`.
- A form that is `signed-in` takes the name and account from `ctx.visitor` and nowhere else (spec/05, Who is visiting). `formsShow` gives the name back only to that person. A visitor never reads submissions: that is `ctx.user`'s.
- `tell()` emails the addresses in the `notify` setting after a submission is kept, through `ctx.mail`. The message never has an answer, a name or an address in it, and nobody who sends a form gets one. Mail that fails never fails the submission.
- `formsImport` is the one other way in for submissions. It is for editors, runs no hook and sends no mail, never takes an account from the file, and gives each submission the id the file says (`i` and hex), which is how the same one is known again. What somebody once said is kept as its words when it does not fit its question, never dropped.
- The check is signed for one form, runs out, and is used once. The server says how much work it is (`BITS`, the same in Node and PHP).
- An answer is text. The screen, the CSV and the view never treat it as markup, and the CSV keeps a spreadsheet from reading one as a formula.
- When the store is full, refuse new submissions. Never drop old ones to make room.
- Use `ctx.now()`, never the runtime clock.
- Both elements read one list of words (`namespace: "forms"`), so a word means the same in both files.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/forms` (Node, PHP and parity); `node tests/check-locales.mjs --write` after changing any English, then translate what changed.

## Diagnose
- A 409 with `again`: the check ran out (two hours), was used already, or was for another form. The block asks for a new one and sends again by itself, once.
- A visitor gets 403: the request came from another site's page.
- The page shows nothing: the form was deleted or the plugin that ships it is off. Someone signed in sees a note.
- No email comes: the log says why (`off`: email is not set up for this HAX, or it runs on HAXiam; `recipient`: an address is wrong). A message the mail server refused is in the server's own log.
- Old submissions are still there: `keepDays` is applied when submissions are read, sent or deleted, and by the `prune` schedule where the backend runs schedules (https://github.com/haxtheweb/issues/issues/3581).

## Upgrade notes
0.7.0: entries of type `step` and `calculation`, `showWhen` on any entry, `worth` on choices. Forms already made are the same. The builder names a question when it is added. An element that extends these has the new parts only if its `types` has `step` (quiz has none).
0.6.0: `formsImport` and **Import** on the screen. Nothing stored changes. A plugin that extends the screen shows the button only when its `operations` name an `import`.
0.4.0: new setting `notify` (who is emailed about each submission) and the `mail:send` capability. Empty until someone fills it in. On a backend without `ctx.mail` nothing is sent.
0.3.0: `FormsBuilder` and `FormsForm` can be extended by a plugin that depends on this one (quiz does); their statics say what differs. Core's export and erase of one person find signed-in submissions by `account`.
0.2.0: a form can be from the person signed in (`from: signed-in`), a private site's forms open for its visitors, and a submission may have `account`. Nothing stored changes.
0.1.0 is the first version.
