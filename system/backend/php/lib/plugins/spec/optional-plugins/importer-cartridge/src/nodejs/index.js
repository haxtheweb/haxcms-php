// Common Cartridge importer (Node). Mirrored in src/php/Plugin.php; identical output.
// Reads an IMS Common Cartridge (.imscc, versions 1.0 to 1.3) through ctx.archive.read and returns its pages for a new
// site. Canvas exports are recognised by their course_settings/ folder, which adds the syllabus, assignment settings
// and the announcement flag. XML is read with the same regular expressions in both runtimes.
// ---- HTML clean-up by scanning, not by regex replacement, so nested or broken markup cannot reassemble into a tag
// that a single pass missed. Same algorithm as the twin in Plugin.php.
// the ">" closing the tag that opens at lt (quoted attribute values may hold ">"); -1 when it never closes, -2 when
// another "<" comes first (then the first one is text)
const tagEnd = (s, lt) => {
  let q = "";
  for (let i = lt + 1; i < s.length; i++) {
    const c = s[i];
    if (q) { if (c === q) q = ""; } else if (c === '"' || c === "'") q = c; else if (c === ">") return i; else if (c === "<") return -2;
  }
  return -1;
};
const TAG_NAME = /^(\/?)([A-Za-z][A-Za-z0-9-]*)/;
const SPACE_CHAR = /[ \t\n\r\f\v]/;
const NAME_END = /[\s/=]/;
// a tag's source (between < and >) without on* event handler attributes
const withoutHandlers = (raw) => {
  const m = TAG_NAME.exec(raw);
  if (!m) return raw;
  let out = m[0];
  let i = m[0].length;
  while (i < raw.length) {
    let j = i;
    while (j < raw.length && (SPACE_CHAR.test(raw[j]) || raw[j] === "/")) j++;
    if (j >= raw.length) { out += raw.slice(i); break; }
    let k = j;
    while (k < raw.length && !NAME_END.test(raw[k])) k++;
    const name = raw.slice(j, k);
    let e = k;
    let w = k;
    while (w < raw.length && SPACE_CHAR.test(raw[w])) w++;
    if (raw[w] === "=") {
      w++;
      while (w < raw.length && SPACE_CHAR.test(raw[w])) w++;
      const q = raw[w];
      if (q === '"' || q === "'") { const close = raw.indexOf(q, w + 1); e = close < 0 ? raw.length : close + 1; } else { e = w; while (e < raw.length && !SPACE_CHAR.test(raw[e])) e++; }
    }
    if (name.slice(0, 2).toLowerCase() !== "on") out += raw.slice(i, e);
    i = e > i ? e : i + 1;
  }
  return out;
};
// drops each element in `blocks` with its content, each tag in `tags` (opening or closing), every on* attribute,
// and comments when `comments` is true; an unterminated tag, or a block never closed, drops the rest
const cleanHtml = (html, blocks, tags, comments) => {
  const s = String(html ?? "");
  const lower = s.replace(/[A-Z]/g, (c) => c.toLowerCase()); // ASCII only, so indexes line up with s
  let out = "";
  let i = 0;
  while (i < s.length) {
    const lt = s.indexOf("<", i);
    if (lt < 0) { out += s.slice(i); break; }
    out += s.slice(i, lt);
    if (s.startsWith("<!--", lt)) {
      const end = s.indexOf("-->", lt + 4);
      const next = end < 0 ? s.length : end + 3;
      if (!comments) out += s.slice(lt, next);
      i = next;
      continue;
    }
    const m = TAG_NAME.exec(s.slice(lt + 1, lt + 65));
    // a "<" that starts no tag is written escaped, so nothing dropped after it can join it into one
    if (!m) { out += "&lt;"; i = lt + 1; continue; }
    const gt = tagEnd(s, lt);
    if (gt === -2) { out += "&lt;"; i = lt + 1; continue; }
    if (gt < 0) break;
    const name = m[2].toLowerCase();
    if (!m[1] && blocks.includes(name)) {
      const close = lower.indexOf(`</${name}`, gt + 1);
      if (close < 0) break;
      const closeGt = s.indexOf(">", close);
      i = closeGt < 0 ? s.length : closeGt + 1;
      continue;
    }
    if (blocks.includes(name) || tags.includes(name)) { i = gt + 1; continue; }
    out += `<${m[1] ? s.slice(lt + 1, gt) : withoutHandlers(s.slice(lt + 1, gt))}>`;
    i = gt + 1;
  }
  return out;
};

// announcements are not imported: dated messages to one class have no place in a site yet; they are counted in
// stats.skipped.announcement (an announcement entity type is a follow-up)
const KINDS = ["syllabus", "page", "assignment", "discussion", "quiz", "link"];
const GROUPS = [["assignment", "Assignments"], ["discussion", "Discussions"], ["quiz", "Quizzes"], ["link", "Links"]];
const MEDIA = "\\.(png|jpe?g|gif|webp|svg|pdf|mp3|m4a|mp4|webm|vtt|srt|docx?|pptx?|xlsx?|csv|txt)$";

const decode = (s) => String(s ?? "").replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&quot;/g, '"').replace(/&#39;|&apos;/g, "'").replace(/&nbsp;/g, " ").replace(/&amp;/g, "&");
const tag = (xml, name) => { const m = new RegExp(`<${name}(?:\\s[^>]*)?>([\\s\\S]*?)</${name}>`).exec(String(xml ?? "")); return m ? m[1].trim() : ""; };
const attr = (attrs, name) => { const m = new RegExp(`(?:^|\\s)${name}="([^"]*)"`).exec(attrs); return m ? decode(m[1]) : ""; };
// plain text of a fragment: everything from a "<" to the next ">" is left out by scanning (an unclosed "<" drops the
// rest), so no tag can be left behind; entities are decoded afterwards
const untag = (s) => {
  let out = "";
  let i = 0;
  while (i < s.length) {
    const lt = s.indexOf("<", i);
    if (lt < 0) { out += s.slice(i); break; }
    out += s.slice(i, lt);
    const gt = s.indexOf(">", lt + 1);
    if (gt < 0) break;
    i = gt + 1;
  }
  return out;
};
const text = (s) => decode(untag(String(s ?? ""))).replace(/\s+/g, " ").trim();
const body = (html) => { const m = /<body[^>]*>([\s\S]*)<\/body>/i.exec(html); return (m ? m[1] : html).trim(); };
const slugify = (s) => String(s).toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "").slice(0, 80);
// where a file of the cartridge lives in the new site: files/<path under web_resources>, each segment made safe
const sitePath = (p) => `files/${String(p).replace(/^web_resources\//, "").split("/").map((x) => x.replace(/[^A-Za-z0-9._-]+/g, "-").replace(/^\.+/, "")).filter(Boolean).join("/")}`;
const unescapePath = (p) => { try { return decodeURIComponent(p); } catch (e) { return p; } };
const clean = (html) => cleanHtml(body(String(html ?? "")), ["script", "style"], ["html", "head", "meta", "title", "body"], false).trim();

// A course's links to itself are tokens in place of a URL, written as $TOKEN$ or %24TOKEN%24:
//   IMS-CC-FILEBASE/<path>                 a course file (IMS_CC_FILEBASE: an older Canvas spelling, still in exports)
//   WIKI_REFERENCE/pages/<page>            a page (wiki_content/<page>.html)
//   CANVAS_OBJECT_REFERENCE/<kind>/<id>    a resource by its identifier (a module has no page of its own)
//   CANVAS_COURSE_REFERENCE/<place>        a place in the course's navigation
const TOKEN = /^(?:\$|%24)(IMS[-_]CC[-_]FILEBASE|WIKI_REFERENCE|CANVAS_OBJECT_REFERENCE|CANVAS_COURSE_REFERENCE)(?:\$|%24)\/([^?#]*)/;
const MISSING = "#cartridge-missing";

/**
 * Points a page's links at the new site: a course file at its place under files/, a page or resource at the page
 * made from it. A link that has nowhere to go (a file the export left out, a module, the course's navigation) is
 * unwrapped to its text, an image of a missing file removed, and both counted. Canvas's data-api-* attributes,
 * which hold the old course's API addresses, go.
 *
 * @param {string} html   A page's cleaned content.
 * @param {object} where  { media: { path: size }, slugs: { resource id: slug }, pages: { wiki file: resource id } }
 * @param {object} links  Counts, added to: { pages, files, unresolved, missingFiles }.
 * @returns {string}
 */
const relink = (html, where, links) => {
  const resolve = (value) => {
    const m = TOKEN.exec(value);
    if (!m) return value;
    const [, token, rest] = m;
    const path = unescapePath(rest);
    if (/FILEBASE$/.test(token)) {
      // web_resources/files/<x> is how the canvas_cc gem names web_resources/<x>
      const found = [`web_resources/${path}`, path.startsWith("files/") ? `web_resources/${path.slice(6)}` : ""].find((p) => p && where.media[p] !== undefined);
      if (found) { links.files++; return sitePath(found); }
      links.missingFiles++;
      return MISSING;
    }
    let id = "";
    if (token === "WIKI_REFERENCE" && path.startsWith("pages/")) id = where.pages[`wiki_content/${path.slice(6).replace(/\/$/, "")}.html`] || "";
    if (token === "CANVAS_OBJECT_REFERENCE") id = path.split("/")[1] || "";
    if (id && where.slugs[id]) { links.pages++; return where.slugs[id]; }
    links.unresolved++;
    return MISSING;
  };
  return html
    .replace(/\sdata-api-[a-z-]+="[^"]*"/g, "")
    .replace(/(\s(?:href|src|poster|data)=)"([^"]*)"/g, (m, a, v) => `${a}"${resolve(v)}"`)
    .replace(/<a\b[^>]*\shref="#cartridge-missing"[^>]*>([\s\S]*?)<\/a\s*>/g, "$1")
    .replace(/<img\b[^>]*\ssrc="#cartridge-missing"[^>]*>/g, "")
    .replace(/\s(?:href|src|poster|data)="#cartridge-missing"/g, "");
};

/** The manifest's resources, in file order: { id, type, href, files, deps }. */
const readResources = (manifest) => [...manifest.matchAll(/<resource\b([^>]*?)(?:\/>|>([\s\S]*?)<\/resource>)/g)].map((m) => ({
  id: attr(m[1], "identifier"), type: attr(m[1], "type"), href: attr(m[1], "href"),
  files: [...String(m[2] ?? "").matchAll(/<file\b([^>]*?)\/?>/g)].map((f) => attr(f[1], "href")).filter(Boolean),
  deps: [...String(m[2] ?? "").matchAll(/<dependency\b([^>]*?)\/?>/g)].map((d) => attr(d[1], "identifierref")).filter(Boolean),
}));

/** The organization tree as a flat list in document order: { title, ref, depth }; the untitled root is left out. */
const readOutline = (manifest) => {
  const org = tag(manifest, "organizations");
  const out = [];
  let depth = 0;
  let open = null;
  for (const m of org.matchAll(/<item\b([^>]*?)(\/?)>|<\/item>|<title>([\s\S]*?)<\/title>/g)) {
    if (m[0] === "</item>") { depth--; open = null; continue; }
    if (m[3] !== undefined) { if (open) { open.title = text(m[3]); open = null; } continue; }
    const node = { title: "", ref: attr(m[1], "identifierref"), depth };
    out.push(node);
    if (m[2] === "/") continue;
    open = node;
    depth++;
  }
  return out.filter((n) => n.title !== "");
};

// ---- Quizzes: QTI 1.2 items become HAX question elements (Canvas question_type or IMS CC cc_profile) ----
const QTYPES = {
  multiple_choice_question: "mc", "cc.multiple_choice.v0p1": "mc",
  multiple_answers_question: "ma", "cc.multiple_response.v0p1": "ma",
  true_false_question: "tf", "cc.true_false.v0p1": "tf",
  short_answer_question: "sa", "cc.fib.v0p1": "sa", "cc.pattern_match.v0p1": "sa",
  numerical_question: "num",
  matching_question: "match",
  fill_in_multiple_blanks_question: "fimb",
  multiple_dropdowns_question: "dd",
  text_only_question: "text",
};
const escAttr = (s) => String(s).replace(/&/g, "&amp;").replace(/"/g, "&quot;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
// a number as the shortest text that reads back the same, integers without a decimal point (as PHP's twin writes it)
const num = (n) => String(n);
// a QTI value as a number: NaN when it is empty or not numeric (as is_numeric in PHP's twin)
const toNum = (v) => (v === null || v === undefined || String(v).trim() === "" || !/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/.test(String(v).trim()) ? NaN : Number(v));
// a prompt with more than text (media, lists, tables, links) is kept whole in the element's content slot
const RICH = /<(img|video|audio|iframe|table|ul|ol|pre|figure|math|a|object|embed)\b/i;
const mattext = (xml) => { const m = /<mattext\b[^>]*>([\s\S]*?)<\/mattext>/.exec(String(xml ?? "")); return m ? decode(m[1]).trim() : ""; };
const qtiType = (item) => {
  const m = /<fieldlabel>\s*(question_type|cc_profile)\s*<\/fieldlabel>\s*<fieldentry>([^<]*)<\/fieldentry>/.exec(item);
  return m ? m[2].trim() : "";
};
/** What the item's scoring conditions accept: [{ respident, value }] from every condition that gives points, with
 * the values under <not> left out; and the vargte / varlte bounds for numbers. */
const qtiCorrect = (item) => {
  const out = { pairs: [], gte: null, lte: null };
  for (const c of String(item).matchAll(/<respcondition\b[^>]*>([\s\S]*?)<\/respcondition>/g)) {
    const set = /<setvar\b[^>]*>([^<]*)<\/setvar>/.exec(c[1]);
    if (!set || !(toNum(set[1]) > 0)) continue;
    const cond = (tag(c[1], "conditionvar") || c[1]).replace(/<not>[\s\S]*?<\/not>/g, "");
    for (const v of cond.matchAll(/<varequal\b([^>]*)>([^<]*)<\/varequal>/g)) out.pairs.push({ respident: attr(v[1], "respident"), value: decode(v[2]).trim() });
    const g = /<vargte\b[^>]*>([^<]*)<\/vargte>/.exec(cond);
    const l = /<varlte\b[^>]*>([^<]*)<\/varlte>/.exec(cond);
    if (g && out.gte === null) out.gte = decode(g[1]).trim();
    if (l && out.lte === null) out.lte = decode(l[1]).trim();
  }
  return out;
};
/** The item's response_lid blocks in order: { ident, label (its own material), choices: [{ ident, text }] }. */
const qtiLids = (item) => [...String(item).matchAll(/<response_lid\b([^>]*)>([\s\S]*?)<\/response_lid>/g)].map((m) => {
  const own = m[2].replace(/<render_choice\b[\s\S]*<\/render_choice>/, "");
  return {
    ident: attr(m[1], "ident"),
    label: text(mattext(tag(own, "material"))),
    choices: [...m[2].matchAll(/<response_label\b([^>]*)>([\s\S]*?)<\/response_label>/g)].map((l) => ({ ident: attr(l[1], "ident"), text: text(mattext(l[2])) })),
  };
});
const feedbackOf = (item, ident) => {
  const m = new RegExp(`<itemfeedback\\b[^>]*ident="${ident}"[^>]*>([\\s\\S]*?)</itemfeedback>`).exec(String(item));
  return m ? clean(mattext(m[1])) : "";
};
const input = (value, correct) => `<input type="checkbox" value="${escAttr(value)}"${correct ? ' data-correct="true"' : ""}>`;
/**
 * One QTI item as HAX markup: { html, type } when it became a question element (or text for a text-only item),
 * { html, type, unconverted: true } when it has no element yet (the prompt is kept so nothing is lost).
 */
const qtiItem = (item) => {
  const type = qtiType(item);
  const kind = QTYPES[type] || "";
  const promptHtml = clean(mattext(tag(tag(item, "presentation"), "material")));
  const prompt = text(promptHtml);
  const keep = { html: promptHtml, type: type || "unknown", unconverted: true };
  if (kind === "text") return { html: promptHtml, type };
  if (kind === "") return keep;
  const correct = qtiCorrect(item);
  const lids = qtiLids(item);
  const slots = [];
  if (RICH.test(promptHtml)) slots.push(`<div slot="content">${promptHtml}</div>`);
  const good = feedbackOf(item, "correct_fb");
  const bad = feedbackOf(item, "general_incorrect_fb");
  if (good) slots.push(`<div slot="feedbackCorrect">${good}</div>`);
  if (bad) slots.push(`<div slot="feedbackIncorrect">${bad}</div>`);
  const el = (tagName, attrs, inner) => ({ html: `<${tagName} question="${escAttr(prompt)}"${attrs}>${slots.join("")}${inner}</${tagName}>`, type });
  const isRight = (lid, choice) => correct.pairs.some((p) => p.respident === lid && p.value === choice);
  if (kind === "mc" || kind === "ma" || kind === "tf") {
    const lid = lids[0];
    if (!lid || !lid.choices.length || !lid.choices.some((c) => isRight(lid.ident, c.ident))) return keep;
    const tagName = kind === "tf" ? "true-false-question" : "multiple-choice";
    return el(tagName, kind === "mc" ? " single-option" : "", lid.choices.map((c) => input(c.text, isRight(lid.ident, c.ident))).join(""));
  }
  if (kind === "sa") {
    const answers = [...new Set(correct.pairs.map((p) => p.value).filter((v) => v !== ""))];
    if (!answers.length) return keep;
    return el("short-answer-question", "", answers.map((a) => input(a, true)).join(""));
  }
  if (kind === "num") {
    const exact = correct.pairs.find((p) => Number.isFinite(toNum(p.value)));
    const lo = toNum(correct.gte);
    const hi = toNum(correct.lte);
    let value;
    let tolerance = 0;
    if (exact) {
      value = exact.value;
      if (Number.isFinite(lo) && Number.isFinite(hi)) tolerance = Math.max(toNum(exact.value) - lo, hi - toNum(exact.value));
    } else if (Number.isFinite(lo) && Number.isFinite(hi)) {
      value = num((lo + hi) / 2);
      tolerance = (hi - lo) / 2;
    } else return keep;
    return el("numeric-question", ` tolerance="${num(tolerance)}" tolerance-type="absolute"`, input(value, true));
  }
  if (kind === "match") {
    const pairs = [];
    for (const lid of lids) {
      const right = lid.choices.find((c) => isRight(lid.ident, c.ident));
      if (lid.label && right) pairs.push(input(lid.label, true).replace(' type="checkbox"', "") + input(right.text, false).replace(' type="checkbox"', ""));
    }
    if (!pairs.length) return keep;
    return el("matching-question", "", pairs.join(""));
  }
  // fill in blanks and dropdowns: [name] in the prompt becomes [a~b] (any of these) or [right|wrong|wrong] (pick one);
  // a blank may hold several words (haxtheweb/issues#3492); whitespace runs become one space, as the element reads them,
  // and an answer holding [ ] | or ~ cannot be written, so its question keeps its prompt
  let statement = prompt;
  for (const lid of lids) {
    const name = lid.label || lid.ident.replace(/^response_/, "");
    const text = (c) => c.text.replace(/\s+/g, " ").trim();
    const right = lid.choices.filter((c) => isRight(lid.ident, c.ident)).map(text);
    const words = kind === "dd" ? [right[0], ...lid.choices.map(text).filter((t) => t !== right[0])] : right;
    if (!right.length || words.some((w) => w === "" || /[[\]|~]/.test(w)) || !statement.includes(`[${name}]`)) return keep;
    statement = statement.split(`[${name}]`).join(`[${words.join(kind === "dd" ? "|" : "~")}]`);
  }
  if (!lids.length) return keep;
  return { html: `<fill-in-the-blanks question="${escAttr(kind === "dd" ? "Choose the right words" : "Fill in the blanks")}" statement="${escAttr(statement)}">${slots.join("")}</fill-in-the-blanks>`, type };
};
/** A quiz's page: its description, then each item as a question element; stats of what converted. */
const quizPage = (qti, description) => {
  const blocks = [];
  const unconverted = {};
  let converted = 0;
  if (description) blocks.push(description);
  for (const m of String(qti).matchAll(/<item\b([^>]*)>([\s\S]*?)<\/item>/g)) {
    const q = qtiItem(m[2]);
    if (q.unconverted) unconverted[q.type] = (unconverted[q.type] || 0) + 1;
    else if (q.type !== "text_only_question") converted++;
    if (q.html) blocks.push(q.html);
  }
  const left = Object.values(unconverted).reduce((a, b) => a + b, 0);
  if (left) blocks.push(`<p>${left === 1 ? "1 question" : `${left} questions`} could not be made into question elements; ${left === 1 ? "its prompt is" : "their prompts are"} above.</p>`);
  return { content: blocks.join("\n"), converted, unconverted };
};

/** One entry per importable resource: { id, kind, title, content, published, position, seq }. */
const classify = (resources, texts) => {
  const byId = {};
  for (const r of resources) byId[r.id] = r;
  const entries = [];
  const skipped = { lti: 0, announcement: 0 };
  resources.forEach((r, seq) => {
    const main = r.href || r.files[0] || "";
    const e = { id: r.id, kind: "", title: "", content: "", published: true, position: 0, seq };
    if (r.type.startsWith("imsdt_")) {
      const topic = texts[main] ?? "";
      e.kind = "discussion";
      e.title = text(tag(topic, "title"));
      e.content = clean(decode(tag(topic, "text")));
      for (const d of r.deps) {
        const meta = texts[(byId[d] && (byId[d].href || byId[d].files[0])) || ""] ?? "";
        if (!meta.includes("<topicMeta")) continue;
        if (tag(meta, "type") === "announcement") e.kind = "announcement";
        e.position = Number(tag(meta, "position")) || 0;
        if (tag(meta, "workflow_state") !== "" && tag(meta, "workflow_state") !== "active") e.published = false;
      }
    } else if (r.type.startsWith("imsqti_")) {
      // Canvas keeps its full question types (matching, numbers, blanks) in non_cc_assessments/<id>.xml.qti and its
      // description in assessment_meta.xml, both in a dependency; the cartridge's own QTI is the fallback
      const depFiles = r.deps.flatMap((d) => (byId[d] ? [byId[d].href, ...byId[d].files] : [])).filter(Boolean);
      const full = depFiles.find((f) => /^non_cc_assessments\/.*\.qti$/.test(f) && texts[f] !== undefined);
      const metaFile = depFiles.find((f) => /assessment_meta\.xml$/.test(f));
      const qti = texts[full || main] ?? "";
      const meta = metaFile ? texts[metaFile] ?? "" : "";
      const m = /<assessment\b([^>]*)>/.exec(qti);
      e.kind = "quiz";
      e.title = text(tag(meta, "title")) || (m ? attr(m[1], "title") : "");
      const page = quizPage(qti, clean(decode(tag(meta, "description"))));
      e.content = page.content;
      e.questions = { converted: page.converted, unconverted: page.unconverted };
      if (tag(meta, "available") === "false") e.published = false;
    } else if (r.type.startsWith("imswl_")) {
      const wl = texts[main] ?? "";
      const m = /<url\b([^>]*)>/.exec(wl);
      const url = m ? attr(m[1], "href") : "";
      if (!/^https?:\/\//.test(url)) return;
      e.kind = "link";
      e.title = text(tag(wl, "title")) || url;
      e.content = `<p><a href="${url.replace(/&/g, "&amp;").replace(/"/g, "&quot;").replace(/</g, "&lt;")}">${e.title.replace(/&/g, "&amp;").replace(/</g, "&lt;")}</a></p>`;
    } else if (r.type.startsWith("imsbasiclti_")) {
      skipped.lti++;
      return;
    } else {
      if (r.files.some((f) => f.startsWith("course_settings/"))) return; // Canvas course settings; the syllabus is read on its own
      const settings = r.files.find((f) => f.endsWith("/assignment_settings.xml"));
      const page = /\.html?$/i.test(main) ? main : r.files.find((f) => /\.html?$/i.test(f));
      if (!page) return; // a media file, a Canvas meta file, or a dependency of another resource
      const html = texts[page] ?? "";
      e.kind = settings ? "assignment" : "page";
      e.title = (settings ? text(tag(texts[settings] ?? "", "title")) : "") || text(tag(html, "title")).replace(/^Assignment: /, "") || page.split("/").pop().replace(/\.html?$/i, "");
      e.content = clean(html);
      if (settings) {
        e.position = Number(tag(texts[settings] ?? "", "position")) || 0;
        const state = tag(texts[settings] ?? "", "workflow_state");
        if (state !== "" && state !== "published") e.published = false;
      } else if (/<meta name="workflow_state" content="unpublished"/.test(html)) e.published = false;
    }
    if (e.kind === "announcement") { skipped.announcement++; return; }
    if (e.title === "") e.title = "Untitled";
    entries.push(e);
  });
  return { entries, skipped };
};

/**
 * Turns the text entries of a cartridge into the import.platform result.
 *
 * @param {object} texts    { path: text } for the manifest and every .xml and .html entry.
 * @param {object} media    { path: size } for the media entries (listed, never read: core copies them from the upload).
 * @param {string} name     The uploaded file's name.
 * @param {string[]} include  The kinds to bring over; empty means all.
 * @returns {object}  { title, items, files?, site, stats } or { error }.
 */
export function convert(texts, media, name, include) {
  const manifest = texts["imsmanifest.xml"];
  if (!manifest || !manifest.includes("<manifest")) return { error: "the file is not a Common Cartridge (no imsmanifest.xml)" };
  const want = (k) => include.length === 0 || include.includes(k);
  const canvas = Object.keys(texts).some((k) => k.startsWith("course_settings/"));
  const resources = readResources(manifest);
  const { entries, skipped } = classify(resources, texts);
  const byId = {};
  for (const e of entries) byId[e.id] = e;
  const items = [];
  const slugs = {};
  const counts = {};
  for (const k of KINDS) counts[k] = 0;
  const itemSource = {};
  const add = (title, content, parent, published, kind, source) => {
    let slug = slugify(title) || "page";
    if (slugs[slug]) { let n = 2; while (slugs[`${slug}-${n}`]) n++; slug = `${slug}-${n}`; }
    slugs[slug] = true;
    const item = { id: `item-${items.length + 1}`, title, slug, parent, order: items.length, content };
    if (!published) item.metadata = { published: false };
    items.push(item);
    if (source) itemSource[item.id] = source;
    if (kind) counts[kind]++;
    return item.id;
  };
  const syllabus = clean(texts["course_settings/syllabus.html"] ?? "");
  if (syllabus !== "" && want("syllabus")) add("Syllabus", syllabus, null, true, "syllabus");
  // the outline first: modules become parent pages, their items the pages under them
  const used = {};
  const parents = [];
  for (const n of readOutline(manifest)) {
    const parent = n.depth > 1 ? parents[n.depth - 1] ?? null : null;
    if (n.ref === "") { parents[n.depth] = add(n.title, "", parent, true, ""); continue; }
    const e = byId[n.ref];
    if (!e || used[e.id] || !want(e.kind)) continue;
    used[e.id] = true;
    parents[n.depth] = add(n.title || e.title, e.content, parent, e.published, e.kind, e.id);
  }
  // then whatever no module holds: pages at the top, the rest under one parent page per kind, in the course's order
  const rest = entries.filter((e) => !used[e.id] && want(e.kind)).sort((a, b) => a.position - b.position || a.seq - b.seq);
  for (const e of rest) if (e.kind === "page") add(e.title, e.content, null, e.published, e.kind, e.id);
  for (const [kind, label] of GROUPS) {
    const group = rest.filter((e) => e.kind === kind);
    if (!group.length) continue;
    const parent = add(label, "", null, true, "");
    for (const e of group) add(e.title, e.content, parent, e.published, e.kind, e.id);
  }
  const questions = { converted: 0, unconverted: {} };
  for (const it of items) {
    const e = byId[itemSource[it.id]];
    if (!e || !e.questions) continue;
    questions.converted += e.questions.converted;
    for (const [k, n] of Object.entries(e.questions.unconverted)) questions.unconverted[k] = (questions.unconverted[k] || 0) + n;
  }
  // links last, once every page has its slug
  const bySource = {};
  for (const it of items) if (itemSource[it.id] && bySource[itemSource[it.id]] === undefined) bySource[itemSource[it.id]] = it.slug;
  const pages = {};
  for (const r of resources) for (const p of [r.href, ...r.files]) if (p && p.startsWith("wiki_content/") && pages[p] === undefined) pages[p] = r.id;
  const links = { pages: 0, files: 0, unresolved: 0, missingFiles: 0 };
  for (const it of items) it.content = relink(it.content, { media, slugs: bySource, pages }, links);
  const files = Object.keys(media).filter((p) => !p.startsWith("course_settings/")).sort().map((p) => ({ path: sitePath(p), entry: p }));
  const course = text(tag(tag(manifest, "lomimscc:title") || tag(manifest, "lom:title"), "lomimscc:string") || tag(tag(manifest, "lom:title"), "lom:string"));
  const title = String(name || "").replace(/\.(imscc|zip)$/i, "").trim() || course || "Imported course";
  const out = { title, items };
  if (files.length) out.files = files;
  if (course !== "") out.site = { description: course };
  out.stats = { flavor: canvas ? "canvas" : "ims", version: tag(manifest, "schemaversion"), kinds: counts, files: files.length, links, questions, skipped };
  return out;
}

// ---- inspect: what convert would bring over, counted, with no page content and no file data ----

/** The imported pages' outline, titles only: [{ title, children? }], in the order convert lists them. */
function outlineOf(items) {
  const byId = new Map();
  const top = [];
  for (const it of items) {
    const node = { title: it.title };
    byId.set(it.id, node);
    const parent = it.parent === null ? undefined : byId.get(it.parent);
    if (parent) (parent.children || (parent.children = [])).push(node);
    else top.push(node);
  }
  return top;
}

/**
 * A converted cartridge counted: { title, kinds: { <kind>: count (those present), files }, selectable, outline, warnings? }, or
 * the error. Warnings name what is left out: skipped kinds, question types that do not convert, links with nowhere
 * to go and files the course links to but does not hold.
 */
export function inspectOf(out) {
  if (!out || out.error) return out;
  const s = out.stats;
  const kinds = {};
  for (const k of KINDS) if (s.kinds[k]) kinds[k] = s.kinds[k];
  kinds.files = s.files;
  const warnings = [];
  for (const [k, n] of Object.entries(s.skipped || {})) if (n) warnings.push(`not imported: ${k} (${n})`);
  for (const [k, n] of Object.entries((s.questions && s.questions.unconverted) || {})) warnings.push(`not converted: question type ${k} (${n})`);
  if (s.links && s.links.unresolved) warnings.push(`links with nowhere to go become text (${s.links.unresolved})`);
  if (s.links && s.links.missingFiles) warnings.push(`files the course links to are missing (${s.links.missingFiles})`);
  // every kind it counts can be left out (input.include); files follow the pages
  const result = { title: out.title, kinds, selectable: KINDS.filter((k) => s.kinds[k]), outline: outlineOf(out.items) };
  if (warnings.length) result.warnings = warnings;
  return result;
}

/** convert and inspect: unpack the cartridge and convert it. */
async function runImport(ctx, input) {
  const f = input && Array.isArray(input.files) && input.files.length ? input.files[0] || {} : null;
  if (!f) return { error: "a Common Cartridge (.imscc) file is required" };
  let texts;
  let media;
  try {
    // the file entry itself goes to ctx.archive ({ name, data } or { name, upload }); media is only listed
    texts = await ctx.archive.read(f, { match: "(^imsmanifest\\.xml|\\.xml|\\.qti|\\.html?)$" });
    media = await ctx.archive.list(f, { match: MEDIA });
  } catch (e) { return { error: "the file is not a zip archive" }; }
  const asked = Array.isArray(input.include) ? input.include : [];
  const include = asked.filter((k) => KINDS.includes(k));
  if (asked.length && !include.length) return { error: `include names no kind a cartridge has (${KINDS.join(", ")})` };
  return convert(texts, media, String(f.name || ""), include);
}

export default {
  contracts: {
    "import.platform": {
      /**
       * Implements contract import.platform, operation convert (dispatch: chosen).
       *
       * Turns a Common Cartridge (.imscc) into pages: the syllabus, the module outline, then pages, assignments, discussions, quizzes and links that no module holds, grouped by kind. Quiz questions become HAX question elements; announcements are counted, not imported. Media goes to files for core to write.
       *
       * @param {object} ctx    Platform context (spec/13); archive.read reads its text and archive.list names its media, which core copies from the upload.
       * @param {object} input  { files: [{ name, data (base64) }], include?: [kinds] } with one .imscc.
       * @returns {Promise<object>}  { title, items, files?, site?, stats } or { error }.
       */
      async convert(ctx, input) {
        return runImport(ctx, input);
      },
      /**
       * Implements contract import.platform, operation inspect.
       *
       * Converts the cartridge the same way convert does and counts what would come over: pages of each kind, the files, the outline of page titles, and what would be left out, so a screen can show "10 pages, 5 quizzes, 120 files" before importing. No page content and no file data come back.
       *
       * @param {object} ctx    Platform context (spec/13), as for convert.
       * @param {object} input  The same input as convert.
       * @returns {Promise<object>}  { title, kinds: { <kind>: count, files }, selectable: [kinds], outline: [{ title, children? }], warnings? } or { error }.
       */
      async inspect(ctx, input) {
        return inspectOf(await runImport(ctx, input));
      },
    },
  },
};
