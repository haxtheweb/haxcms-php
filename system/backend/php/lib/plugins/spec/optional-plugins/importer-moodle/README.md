# Import from Moodle (.mbz) (core)

Turns a Moodle course backup into a new site. In Moodle: **Course administration > Backup**; the file it makes ends in `.mbz`. Everything needed is in that file, so the Moodle site can be offline or gone. Part of https://github.com/haxtheweb/issues/issues/3585.

**As a plugin:** implements the core contract `import.platform` (dispatch `chosen`). The backup is read by `ctx.archive`, core copies the files its pages use straight out of it, and the plugin reaches no network.

Moodle can also export a Common Cartridge, which `importer-cartridge` reads. Use the backup when you have it: it keeps books, lessons, glossaries, what was hidden and more kinds of question, which a cartridge leaves out.

## What goes in

One `.mbz` from Moodle 2 or later, whether Moodle made it as a gzipped tar (the default) or as a zip. A backup of a single activity works too. Choose **no** for "Include enrolled users" when making one: nothing about people is imported, so the file is only larger for it.

## What comes out

| In Moodle | In the new site |
|---|---|
| Course name and summary | The site's title and description. |
| Sections, and subsections | A page each, in the course's order, with the section's summary. The first section, when it has no name of its own, is the front page and carries the course's name. Others with no name are "Section 3", or "Week 3" in a weekly course. A section with no name and nothing in it is left out. |
| Labels, links, files and folders | Part of their section's page, in order. A video or an image shows as one; a link to YouTube or Vimeo becomes `video-player`. |
| Page | A page under its section. |
| Book | A page with its chapters under it, and subchapters under those. |
| Lesson | A page with the lesson's pages under it, in the order they follow one another. Questions become question elements. |
| Glossary | One page: the entries teachers wrote, by name. |
| Assignment | A page with its description, instructions and files. |
| Forum | A page with its description. |
| Quiz | A page with its questions in order, under the quiz's own headings. |
| Hidden sections, activities and chapters | The same pages with `metadata.published: false`. Hidden labels, links and files go to an unpublished page of their own, called "Hidden:" and the section's name. |
| Anything open only under conditions (a date, a group, a grade, something done first) | Unpublished as well, because the new site cannot keep the condition. |
| "Available but not shown on course page" | Published, and left out of the menu. |
| Dates and tags | `metadata.created`, `metadata.updated`, `metadata.tags`. |
| Links between activities, sections and chapters | The imported page, or the file or address itself. |
| Files a page uses | Copied to `files/`, once each. |

HAX hides an unpublished page from visitors, but its text is still in the site's files and `site.json` names it. Delete what has to stay secret before the site is public.

## Questions

| Moodle question | HAX element |
|---|---|
| Multiple choice, one or several answers | `multiple-choice` |
| True/false | `true-false-question` |
| Short answer | `short-answer-question` (an answer with a wildcard is left out) |
| Numerical | `numeric-question`, with its tolerance |
| Matching | `matching-question` |
| Ordering | `sorting-question` |
| Select missing words, drag and drop into text | `fill-in-the-blanks` |
| Embedded answers (cloze) | `fill-in-the-blanks`, when every blank is words to pick, a short answer or an exact number |
| Description | Its text |

Feedback for right and wrong answers comes along. Any other question, and one whose answers are pictures, keeps its prompt and is counted. As with every HAX question element, the right answers are in the page's source.

A quiz that draws questions at random gets a fixed set: the first questions of the category, with the tags asked for, that the quiz does not use already. Questions no quiz uses are counted and left out.

## What stays behind

- **Everything about people.** Users, enrolments, roles, submissions, forum posts, attempts, grades, comments, completion and logs. `users.xml` and the like are never opened, and what sits inside an activity's own file is skipped while it is read. Glossary entries by students are theirs, and stay too.
- **Announcements**, by design: messages to one class.
- **Activities HAX has no equal for:** SCORM, H5P, IMS packages, external tools, wikis, databases, surveys, choices, workshops and plugins. Each is counted by name.
- **Settings:** due dates, grades, time limits, passwords and completion rules.
- **The theme.** Classes, inline styles and layout wrappers.
- **Files of a type HAX does not take**, counted by type.

`stats` reports `release`, `kinds`, `files`, `unpublished`, `links` (`pages`, `files`, `unresolved`, `missingFiles`, `oldSite`), `questions` (`converted`, `unconverted` by type, `random`, `missing`, `unused`), `skipped`, `refused` and, when there is something to say, `markdown` and `people`. More than 2000 pages sets `truncated: true`. `input.include` takes any of `page`, `assignment`, `discussion`, `quiz` and `link`; sections, labels, files and folders always come.

<!-- implements:start (generated by scripts/plugin-docs.mjs from plugin.yaml and the docblocks in the code; do not edit by hand) -->
## What it implements

| Kind | Name | Runs when | What this plugin does |
|---|---|---|---|
| contract | `import.platform` convert | core calls it (chosen) | Turns a Moodle course backup into pages: each section a page, with its labels, links and files in it, and its pages, books, lessons, glossaries, assignments, forums and quizzes under it, in the course's order. |
| contract | `import.platform` inspect | core calls it (chosen) | Converts the backup the same way convert does and counts what would come over: pages of each kind and files, the outline of titles, and what is left out or comes in unpublished, so a screen can show it before importing. |

Each code row matches a docblock (`Implements hook ...`, `Implements operation ...`) directly above the implementation in `src/nodejs` and `src/php`.
<!-- implements:end -->
