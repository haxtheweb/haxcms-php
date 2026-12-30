// Writes this folder's Moodle backups: `node make.mjs`. Everyone and everything in them is made up. They are laid out as
// Moodle lays its own out (backup/moodle2 in Moodle's source); a real backup holds people's names, addresses and work,
// so none is ever kept here.
import { createHash } from "node:crypto";
import { gzipSync } from "node:zlib";
import { writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const NULL = "$@NULL@$";
const esc = (s) => String(s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
const HEAD = '<?xml version="1.0" encoding="UTF-8"?>\n';
/** { a: 1, b: { c: 2 } } as XML; a key "tag#7" is <tag id="7">, a list repeats its parent's own keys. */
const x = (o) => Object.entries(o).map(([k, v]) => { const [name, id] = k.split("#"); const at = id === undefined ? "" : id.includes("=") ? ` ${id}` : ` id="${id.split(".")[0]}"`; return `<${name}${at}>${v && typeof v === "object" ? `\n${x(v)}` : esc(v)}</${name}>\n`; }).join("");

/** A gzipped tar of { path: Buffer | string }, with Moodle's list of what is in it first. */
const tgz = (entries) => {
  const block = (name, body, type = "0") => {
    const h = Buffer.alloc(512);
    h.write(name, 0, 100);
    h.write("0000644\0", 100);
    h.write("0000000\0", 108);
    h.write("0000000\0", 116);
    h.write(`${body.length.toString(8).padStart(11, "0")}\0`, 124);
    h.write("12056176600\0", 136);
    h.write("        ", 148);
    h.write(type, 156);
    h.write("ustar\0" + "00", 257);
    h.write(`${h.reduce((a, b) => a + b, 0).toString(8).padStart(6, "0")}\0 `, 148);
    return Buffer.concat([h, body, Buffer.alloc((512 - (body.length % 512)) % 512)]);
  };
  const names = Object.keys(entries).sort();
  const index = `Moodle archive file index. Count: ${names.length}\n${names.map((n) => `${n}\tf\t${Buffer.byteLength(entries[n])}\t1700000000\n`).join("")}`;
  return gzipSync(Buffer.concat([block(".ARCHIVE_INDEX", Buffer.from(index)), ...names.map((n) => block(n, Buffer.from(entries[n]))), Buffer.alloc(1024)]), { level: 9 });
};

/** A backup's files from a course: { info, sections, activities, files, questions, users }. */
const backup = (c) => {
  const out = {};
  const rows = [];
  (c.files || []).forEach((f, i) => {
    const hash = createHash("sha1").update(f.body).digest("hex");
    if (!f.lost) out[`files/${hash.slice(0, 2)}/${hash}`] = f.body;
    rows.push([`file#${i + 1}`, { contenthash: hash, contextid: f.context, component: f.component, filearea: f.area, itemid: f.item || 0, filepath: f.folder || "/", filename: f.name, userid: 5, filesize: f.body.length, mimetype: "x/y", status: 0, author: "Ada Teacher", sortorder: f.main ? 1 : 0 }]);
    rows.push([`file#${i + 1001}`, { contenthash: "da39a3ee5e6b4b0d3255bfef95601890afd80709", contextid: f.context, component: f.component, filearea: f.area, itemid: f.item || 0, filepath: "/", filename: ".", userid: 5, filesize: 0 }]);
  });
  out["files.xml"] = HEAD + x({ files: Object.fromEntries(rows) });
  out["users.xml"] = `${HEAD}<users><user id="7"><username>sam.student</username><email>sam@students.example</email></user></users>`;
  out["moodle_backup.log"] = "backup by ada.teacher";
  out["course/course.xml"] = HEAD + x({ [`course#id="3" contextid="30"`]: { shortname: "WR1", fullname: c.title, summary: c.summary || "", summaryformat: 1, format: c.format || "topics" } });
  out["questions.xml"] = HEAD + (c.questions || "<question_categories>\n</question_categories>\n");
  for (const s of c.sections) out[`sections/section_${s.id}/section.xml`] = HEAD + x({ [`section#${s.id}`]: { number: s.number, name: s.name ?? NULL, summary: s.summary || "", summaryformat: 1, sequence: s.sequence.join(","), visible: s.visible ?? 1, availabilityjson: s.when || NULL, component: s.owner ? "mod_subsection" : NULL, itemid: s.owner || NULL, timemodified: 1700000000 } });
  for (const a of c.activities) {
    const dir = `activities/${a.mod}_${a.id}`;
    out[`${dir}/module.xml`] = HEAD + x({ [`module#id="${a.id}" version="1"`]: { modulename: a.mod, sectionid: a.section, sectionnumber: 0, added: a.added || 0, visible: a.visible ?? 1, visibleoncoursepage: a.listed ?? 1, availability: a.when || NULL, tags: Object.fromEntries((a.tags || []).map((t, i) => [`tag#${i + 1}`, { name: t.toLowerCase(), rawname: t }])) } });
    out[`${dir}/${a.mod}.xml`] = HEAD + x({ [`activity#id="${a.own || a.id}" moduleid="${a.id}" modulename="${a.mod}" contextid="${a.id + 100}"`]: { [`${a.mod}#${a.own || a.id}`]: { name: a.name, intro: a.intro || "", introformat: a.format ?? 1, timemodified: a.changed || 0, ...a.fields } } });
    out[`${dir}/grades.xml`] = "<activity_gradebook/>";
  }
  const list = (key, rowsOf) => Object.fromEntries(rowsOf.map((r, i) => [`${key}#n="${i}"`, r]));
  out["moodle_backup.xml"] = HEAD + x({ moodle_backup: { information: {
    name: "backup.mbz", backup_release: "4.5", original_wwwroot: "https://moodle.school.example", original_course_fullname: c.title, original_course_format: c.format || "topics", original_course_contextid: 30,
    contents: { activities: list("activity", c.activities.map((a) => ({ moduleid: a.id, sectionid: a.section, modulename: a.mod, title: a.name, directory: `activities/${a.mod}_${a.id}` }))), sections: list("section", c.sections.map((s) => ({ sectionid: s.id, title: s.name || s.number, directory: `sections/section_${s.id}` }))), course: { courseid: 3, title: "WR1", directory: "course" } },
    settings: list("setting", [{ level: "root", name: "users", value: 1 }]),
  } } });
  // "#n=" only keeps the keys apart here
  for (const k of Object.keys(out)) if (k.endsWith(".xml")) out[k] = String(out[k]).replace(/ n="\d+"/g, "");
  return out;
};

const answers = (list, from) => ({ answers: Object.fromEntries(list.map(([text, points, feedback], i) => [`answer#${from + i}`, { answertext: text, answerformat: 1, fraction: Number(points).toFixed(7), feedback: feedback || "", feedbackformat: 1 }])) });
let entry = 0;
const question = (id, type, text, data, more = {}) => {
  entry = id;
  return { [`question_bank_entry#${entry}`]: { questioncategoryid: 1, ownerid: 5, question_version: { [`question_versions#${id}`]: { version: 1, status: more.status || "ready", questions: { [`question#${id}`]: { parent: more.parent || 0, name: `Q${id}`, questiontext: text, questiontextformat: 1, generalfeedback: more.general || "", qtype: type, createdby: 5, ...(data ? { [`plugin_qtype_${type}_question`]: data } : {}), tags: Object.fromEntries((more.tags || []).map((t, i) => [`tag#${i + 1}`, { name: t }])) } } } } } };
};
const ref = (id) => ({ question_reference: { usingcontextid: 1, component: "mod_quiz", questionarea: "slot", questionbankentryid: id, version: NULL } });
const random = (filter) => ({ question_set_reference: { questionscontextid: 1, filtercondition: JSON.stringify(filter) } });
const slots = (list) => Object.fromEntries(list.map((s, i) => [`question_instance#${i + 1}`, { slot: i + 1, page: 1, maxmark: "1.0000000", ...s }]));
const bank = `<question_categories>\n${x({
  "question_category#1": { name: "Rocks", parent: 0, question_bank_entries: {
    ...question(1, "multichoice", '<p>Which rock <em>floats</em>?</p><p><img src="@@PLUGINFILE@@/rock.png" alt="A rock"></p>', { ...answers([["<p>Granite</p>", 0], ["<p>Pumice</p>", 1], ["Slate & shale", 0]], 11), "multichoice#1": { single: 1, correctfeedback: "<p>Yes.</p>", incorrectfeedback: "<p>No.</p>" } }, { general: "<p>Pumice is full of holes.</p>" }),
    ...question(2, "multichoice", "<p>Which are igneous?</p>", { ...answers([["Basalt", 0.5], ["Chalk", -1], ["Granite", 0.5]], 14), "multichoice#2": { single: 0, correctfeedback: "", incorrectfeedback: "" } }),
    ...question(3, "truefalse", "<p>Chalk is a rock.</p>", { ...answers([["False", 0, "It is."], ["True", 1, "Right."]], 17), "truefalse#3": { trueanswer: 18, falseanswer: 17 } }),
    ...question(4, "shortanswer", "<p>Frozen water?</p>", answers([["ice", 1], ["Ice", 1], ["ic*", 1], ["*", 0, "Think cold."]], 20)),
    ...question(5, "numerical", "<p>At what °C does water boil?</p>", { ...answers([["100.0", 1], ["*", 0]], 24), numerical_records: { "numerical_record#1": { answer: 24, tolerance: "0.50" } } }),
    ...question(6, "match", "<p>Match them.</p>", { "matchoptions#1": { correctfeedback: "", incorrectfeedback: "" }, matches: { "match#1": { questiontext: "<p>Sand</p>", answertext: "Sandstone" }, "match#2": { questiontext: "Mud", answertext: "Shale" }, "match#3": { questiontext: "", answertext: "Glass" } } }),
    ...question(7, "gapselect", "<p>Water [[1]] and [[3]].</p>", { ...answers([["flows", 0, "1"], ["burns", 0, "1"], ["freezes", 0, "2"]], 30), "gapselect#1": { correctfeedback: "", incorrectfeedback: "" } }),
    ...question(8, "multianswer", "<p>Ice melts at {#1} degrees and becomes {#2}.</p>", { "multianswer#1": { question: 8, sequence: "9,10" } }),
    ...question(9, "numerical", "{1:NM:=0}", { ...answers([["0", 1]], 34), numerical_records: { "numerical_record#2": { answer: 34, tolerance: "0" } } }, { parent: 8 }),
    ...question(10, "multichoice", "{1:MC:=water~steam}", { ...answers([["steam", 0], ["water", 1]], 36), "multichoice#3": { single: 1 } }, { parent: 8 }),
    ...question(11, "ordering", "<p>From soft to hard.</p>", { ...answers([["Quartz", 3], ["Talc", 1], ["Gypsum", 2]], 40), "ordering#1": { correctfeedback: "" } }),
    ...question(12, "essay", "<p>Tell the story of a pebble.</p>", { "essay#1": { graderinfo: "<p>Key for graders</p>" } }),
    ...question(13, "description", "<p>Now think about rivers.</p>"),
    ...question(14, "shortanswer", "<p>Spare one, tagged.</p>", answers([["river", 1]], 50), { tags: ["Rivers"] }),
    ...question(15, "shortanswer", "<p>Spare two.</p>", answers([["lake", 1]], 51)),
    ...question(16, "shortanswer", "<p>Never used.</p>", answers([["sea", 1]], 52)),
    ...question(17, "shortanswer", "<p>A draft.</p>", answers([["rain", 1]], 53), { status: "draft" }),
  } },
})}</question_categories>\n`;

const png = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==", "base64");
const person = "Sam Student wrote this";
const course = {
  title: "Water & Rock", summary: "<p>How the land was made.</p>", format: "weeks", questions: bank,
  sections: [
    { id: 20, number: 0, sequence: [1, 2, 3] },
    { id: 21, number: 1, name: "Rivers", summary: '<p>Start with <img src="@@PLUGINFILE@@/map.png" alt="A map"></p>', sequence: [5, 4, 6, 7, 8, 9, 10, 999] },
    { id: 22, number: 2, visible: 0, sequence: [11, 12] },
    { id: 23, number: 3, sequence: [13, 14, 15, 16] },
    { id: 24, number: 4, name: "Extra reading", owner: 60, sequence: [17] },
    { id: 25, number: 5, sequence: [] },
    { id: 26, number: 6, name: "After the exam", summary: "<p>The answers.</p>", when: '{"op":"&","c":[{"type":"date","d":">=","t":1800000000}],"showc":[false]}', sequence: [] },
  ],
  activities: [
    { id: 1, mod: "label", section: 20, name: "Welcome...", intro: '<div class="no-overflow" style="color:red"><p id="yui_3_1">Welcome! Read <a href="$@PAGEVIEWBYID*4@$">$@PAGEVIEWBYID*4@$</a> first.</p></div>' },
    { id: 2, mod: "forum", section: 20, name: "Announcements", fields: { type: "news", discussions: { "discussion#1": { name: person, posts: { "post#1": { message: person } } } } } },
    { id: 3, mod: "url", section: 20, name: "Rock cycle", intro: "<p>A film.</p>", fields: { externalurl: "https://youtu.be/abcDEF12345" } },
    { id: 4, mod: "page", section: 21, name: "What a river does", added: 1700000000, changed: 1700005000, tags: ["Rivers", "Erosion"], fields: { contentformat: 1, content: '<h3 class="x">It carries</h3><p>See <a href="$@BOOKVIEWBYIDCH*6*2@$">silt</a>, <a href="$@RESOURCEVIEWBYID*7@$">the sheet</a>, <a href="$@H5PACTIVITYVIEWBYID*16@$">the game</a>, <a href="$@COURSEVIEWBYID*3@$&amp;section=2">week two</a>, <a href="https://moodle.school.example/user/profile.php?id=7">the author</a> and <a href="@@PLUGINFILE@@/gone.pdf">a lost file</a>.</p><p><a href="@@PLUGINFILE@@/big%20river.png?forcedownload=1"><img class="img-fluid" src="@@PLUGINFILE@@/big%20river.png" alt="A &quot;big&quot; river"></a></p><p><video controls="true"><source src="@@PLUGINFILE@@/flow.mp4">film</video></p><script>alert(1)</script><p onclick="x()">End</p>' } },
    { id: 5, mod: "assign", section: 21, name: "Draw a river", intro: "<p>Draw one.</p>", fields: { activity: "<p>Use a pencil.</p>", activityformat: 1, submissions: { "submission#1": { userid: 7, status: person } }, grades: { "grade#1": { userid: 7, grade: "9.0" } } } },
    { id: 6, mod: "book", section: 21, name: "River book", intro: "", fields: { chapters: { "chapter#3": { pagenum: 3, subchapter: 0, title: "Teacher's notes", content: "<p>Not yet.</p>", contentformat: 1, hidden: 1 }, "chapter#1": { pagenum: 1, subchapter: 0, title: "Sources", content: '<p>Where it <a href="#top">starts</a>.</p>', contentformat: 1, hidden: 0 }, "chapter#2": { pagenum: 2, subchapter: 1, title: "Silt", content: "Fine\nmud\n\nand sand", contentformat: 0, hidden: 0 } } } },
    { id: 7, mod: "resource", section: 21, name: "Work sheet", intro: "<p>Print it.</p>" },
    { id: 8, mod: "folder", section: 21, name: "Photos and data" },
    { id: 9, mod: "url", section: 21, name: "The answers", visible: 0, fields: { externalurl: "https://answers.example/?a=1&b=2" } },
    { id: 10, mod: "subsection", own: 60, section: 21, name: "Extra reading" },
    { id: 11, mod: "lesson", section: 22, name: "Down the river", intro: "<p>A walk.</p>", fields: { pages: {
      "page#2": { prevpageid: 1, nextpageid: 3, qtype: 3, qoption: 0, title: "Check", contents: "<p>What did you see?</p>", contentsformat: 1, answers: { "answer#1": { score: 0, grade: 0, answer_text: "<p>A camel</p>", response: "" }, "answer#2": { score: 1, grade: 0, answer_text: "A heron", response: "" } }, attempts: { "attempt#1": { userid: 7, useranswer: person } } },
      "page#1": { prevpageid: 0, nextpageid: 2, qtype: 20, qoption: 0, title: "The spring", contents: "<p>It starts small.</p>", contentsformat: 1 },
      "page#3": { prevpageid: 2, nextpageid: 0, qtype: 10, qoption: 0, title: "Write", contents: "<p>Write about it.</p>", contentsformat: 1 },
    } } },
    { id: 12, mod: "glossary", section: 22, name: "Words", fields: { entries: { "entry#2": { userid: 5, concept: "Silt", definition: "<p>Fine mud.</p>", definitionformat: 1, teacherentry: 1, approved: 1 }, "entry#1": { userid: 5, concept: "Delta", definition: "<p>Where it ends.</p>", definitionformat: 1, teacherentry: 1, approved: 1 }, "entry#3": { userid: 7, concept: person, definition: person, definitionformat: 1, teacherentry: 0, approved: 1 } } } },
    { id: 13, mod: "quiz", section: 23, name: "Rock quiz", intro: "<p>Good luck.</p>", listed: 0, fields: { question_instances: slots([...[1, 2, 3, 4, 5, 6, 7, 8, 11, 12, 13].map(ref), random({ questioncategoryid: "1", includingsubcategories: 0, tags: ["9,rivers"] }), random({ filter: { category: { jointype: 1, values: ["1"], filteroptions: { includesubcategories: false } } } }), random({ questioncategoryid: "1", includingsubcategories: 0, tags: ["4,volcanoes"] }), ref(404)]), sections: { "section#1": { firstslot: 1, heading: "" }, "section#2": { firstslot: 11, heading: "Rivers" } }, attempts: { "attempt#1": { userid: 7, state: person } } } },
    { id: 14, mod: "forum", section: 23, name: "Ask about rocks", intro: "<p>Ask here.</p>", fields: { type: "general", discussions: { "discussion#2": { name: person } } } },
    { id: 15, mod: "wiki", section: 23, name: "Class wiki", fields: { subwikis: { "subwiki#1": { pages: person } } } },
    { id: 16, mod: "h5pactivity", section: 23, name: "Rock game" },
    { id: 17, mod: "page", section: 24, name: "庭", intro: "", format: 1, fields: { content: "# Typed *plain*", contentformat: 4 } },
  ],
  files: [
    { context: 30, component: "course", area: "section", item: 21, name: "map.png", body: png },
    { context: 104, component: "mod_page", area: "content", name: "big river.png", body: Buffer.concat([png, Buffer.from("1")]) },
    { context: 104, component: "mod_page", area: "content", name: "flow.mp4", body: Buffer.from("not really a film") },
    { context: 104, component: "mod_page", area: "content", name: "gone.pdf", body: Buffer.from("lost"), lost: true },
    { context: 107, component: "mod_resource", area: "content", name: "sheet.pdf", body: Buffer.from("%PDF-1.4 sheet"), main: true },
    { context: 108, component: "mod_folder", area: "content", folder: "/data/", name: "levels.csv", body: Buffer.from("day,level\n1,2\n") },
    { context: 108, component: "mod_folder", area: "content", name: "map.png", body: Buffer.concat([png, Buffer.from("2")]) },
    { context: 108, component: "mod_folder", area: "content", name: "tool.exe", body: Buffer.from("MZ") },
    { context: 1, component: "question", area: "questiontext", item: 1, name: "rock.png", body: Buffer.concat([png, Buffer.from("3")]) },
    { context: 105, component: "assignsubmission_file", area: "submission_files", item: 1, name: "sam-river.pdf", body: Buffer.from("%PDF-1.4 by Sam") },
    { context: 7, component: "user", area: "private", name: "sam-diary.txt", body: Buffer.from("private") },
  ],
};
const river = backup(course);
writeFileSync(join(here, "water-and-rock.mbz"), tgz(river));

// Moodle 2.6: questions straight in their category, slots naming them by id, conditions as fields, one activity alone
const old = backup({ title: "Old course", sections: [], activities: [{ id: 5, mod: "quiz", section: 9, name: "Old quiz", fields: { questions: "2,0,1,0", question_instances: { "question_instance#1": { question: 1, grade: "1.0" }, "question_instance#2": { question: 2, grade: "1.0" } } } }] });
old["questions.xml"] = `${HEAD}<question_categories>\n${x({ "question_category#1": { name: "All", parent: 0, questions: { "question#1": { parent: 0, questiontext: "<p>Old one?</p>", questiontextformat: 1, qtype: "truefalse", plugin_qtype_truefalse_question: { ...answers([["True", 1], ["False", 0]], 1), "truefalse#1": { trueanswer: 1, falseanswer: 2 } } }, "question#2": { parent: 0, questiontext: 0, questiontextformat: 1, qtype: "random" }, "question#3": { parent: 0, questiontext: "<p>Drawn?</p>", questiontextformat: 1, qtype: "shortanswer", plugin_qtype_shortanswer_question: answers([["yes", 1]], 5) } } } })}</question_categories>\n`;
old["activities/quiz_5/module.xml"] = `${HEAD}<module id="5" version="1"><modulename>quiz</modulename><visible>1</visible><availablefrom>1500000000</availablefrom></module>`;
delete old["course/course.xml"];
writeFileSync(join(here, "old-quiz.mbz"), tgz(old));
writeFileSync(join(here, "not-moodle.mbz"), tgz({ "readme.txt": "hello" }));
writeFileSync(join(here, "moodle-1.mbz"), tgz({ "moodle.xml": "<MOODLE_BACKUP/>" }));
