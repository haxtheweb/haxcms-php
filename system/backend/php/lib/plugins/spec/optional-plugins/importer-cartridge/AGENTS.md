# AGENTS.md (importer-cartridge)

## Purpose
IMS Common Cartridge (.imscc) to JSON Outline Schema items via import.platform.

## Rules
- Return { title, items, files?, site?, stats } or { error }; never throw.
- Read the cartridge only through ctx.archive.read; no zip or XML library, so Node and PHP parse it the same way.
- Question markup follows the HAX question elements' own light DOM (inputs with data-correct; slots content, feedbackCorrect, feedbackIncorrect); check their demoSchema in webcomponents before changing it.
- Canvas-only files (course_settings/, assignment_settings.xml, topicMeta) are optional: a generic cartridge must import without them.
- Fixtures are synthetic. A real course export holds names, email addresses and meeting links; never commit one.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/importer-cartridge`.

## Diagnose
- No module pages: the cartridge's organization is empty (a Canvas course that never used Modules); content is grouped by kind instead.
- A quiz page keeps a question's prompt as text: its type has no HAX element yet (essay, file upload, calculated), or a blank's answer holds `[`, `]`, `|` or `~`; `stats.questions.unconverted` says which.
- A quiz has fewer questions than in Canvas: the cartridge has no `non_cc_assessments/*.qti`, so the IMS CC QTI was read, which Canvas writes only for the types CC supports.
- No announcements: by design; see `stats.skipped.announcement`.
- A link to a course file became plain text: the export left the file out (counted in stats.links.missingFiles), or its extension is not in the media list at the top of the source.
- A link to a page became plain text: the page was not exported, or the link is to a module or the course navigation, which have no page of their own (stats.links.unresolved).
