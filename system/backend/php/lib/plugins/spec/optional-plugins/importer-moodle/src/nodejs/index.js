// Moodle course backup importer (Node). Mirrored in src/php/Plugin.php; both return identical results.
// Reads a Moodle 2 or later backup (.mbz: a gzipped tar, or a zip) through ctx.archive as data: the course's sections in
// order, the pages, books, assignments, quizzes and links in them, and the files those use. What a backup holds about
// people (users, submissions, posts, attempts, grades, logs) is never opened, or is skipped while the XML is read.
const MAX_PAGES = 2000;
// a course of many small files: far more entries than a document or a site export has (spec/13, maxEntries)
const MAX_ENTRIES = 50000;
const KINDS = ["page", "assignment", "discussion", "quiz", "link"];
// what each kind of Moodle activity becomes; "" goes into its section's own page and is part of it
const MODULES = { page: "page", book: "page", lesson: "page", glossary: "page", assign: "assignment", forum: "discussion", quiz: "quiz", url: "link", label: "", resource: "", folder: "" };
const FILE_TYPES = /\.(jpg|jpeg|png|gif|webp|mp4|webm|mov|mp3|pdf|csv|ppt|pptx|xls|xlsx|doc|docx|rtf|txt|vtt)$/i;
const IMAGE = /\.(jpg|jpeg|png|gif|webp)$/i;
// the file areas that hold what a course's makers put in it; every other area (posts, submissions, attempts) is a person's
const AREAS = { course: ["section", "legacy"], mod_page: ["intro", "content"], mod_book: ["intro", "chapter"], mod_label: ["intro"], mod_url: ["intro"], mod_resource: ["intro", "content"], mod_folder: ["intro", "content"], mod_assign: ["intro", "introattachment", "activityattachment"], mod_quiz: ["intro"], mod_forum: ["intro"], mod_glossary: ["intro", "entry"], mod_lesson: ["intro", "page_contents"], question: ["questiontext", "generalfeedback", "answer", "answerfeedback", "correctfeedback", "incorrectfeedback"], qtype_match: ["subquestion"] };
// XML elements that hold what people did, and bookkeeping this has no use for: skipped as the file is read
const PEOPLE = ["submissions", "grades", "userflags", "plugin_configs", "overrides", "discussions", "subscriptions", "digests", "readposts", "trackedprefs", "attempts", "branches", "timers", "ratings", "comments", "customfields", "question_hints"];
const MISSING = "#moodle-missing";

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

const NAMED = { amp: "&", lt: "<", gt: ">", quot: '"', apos: "'", nbsp: "\u00a0", hellip: "\u2026", ndash: "\u2013", mdash: "\u2014", lsquo: "\u2018", rsquo: "\u2019", ldquo: "\u201c", rdquo: "\u201d", copy: "\u00a9", reg: "\u00ae", trade: "\u2122", eacute: "\u00e9" };
/** Entities as text, one pass: the names above and numbers; anything else stays as written. */
const decode = (s) => String(s ?? "").replace(/&(?:#(\d{1,7})|#[xX]([0-9a-fA-F]{1,6})|([a-zA-Z]{2,8}));/g, (m, dec, hex, name) => {
  if (name !== undefined) return Object.prototype.hasOwnProperty.call(NAMED, name) ? NAMED[name] : m;
  const n = dec !== undefined ? parseInt(dec, 10) : parseInt(hex, 16);
  if (n === 0x85 || n === 0xfeff) return " ";
  return n < 9 || n > 0x10ffff || (n >= 0xd800 && n <= 0xdfff) ? m : String.fromCodePoint(n);
});
const plain = (s) => decode(untag(String(s ?? ""))).replace(/[\s\u00a0]+/g, " ").trim();
const escAttr = (v) => String(v ?? "").replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
const escText = (v) => String(v ?? "").replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
const intOf = (v) => (/^-?\d{1,15}$/.test(String(v ?? "").trim()) ? Number(String(v).trim()) : 0);
// a lookup by names out of the file, so one called "constructor" finds nothing it should not
const lookup = () => Object.create(null);
const bump = (map, key, n = 1) => { map[key] = (map[key] || 0) + n; };
// percent-decoding that leaves what is not valid UTF-8 as it was
const unescapePath = (p) => { try { return decodeURIComponent(p); } catch { return p; } };
/** The last part of a page's address: as HAXCMS.cleanTitle, without outer dashes; "" when nothing is left of it. */
const slugify = (s) => String(s).toLowerCase().replace(/[^a-z0-9_]+/g, "-").replace(/^-+/, "").replace(/-+$/, "").slice(0, 80);
const byText = (a, b) => (a < b ? -1 : a > b ? 1 : 0);

// ---- the backup's XML ----

/**
 * The XML as a tree: { name, attrs (as written), text, kids }. CDATA is text, entities are decoded outside it. Elements
 * named in `skip` are counted and left out with all they hold. Resolves to { root, skipped, complete }: complete is
 * false when the text ends before its elements do; what was read by then is kept.
 */
const parseXml = (source, skip) => {
  // two marks that only one of the two runtimes takes for a space
  const xml = source.replace(/[\u0085\ufeff]/g, " ");
  const root = { name: "", attrs: "", text: "", kids: [] };
  const stack = [root];
  const skipped = lookup();
  let quiet = 0; // how deep inside a skipped element
  let i = 0;
  let complete = true;
  const say = (t) => { if (!quiet) stack[stack.length - 1].text += t; };
  while (i < xml.length) {
    const lt = xml.indexOf("<", i);
    if (lt < 0) { say(decode(xml.slice(i))); break; }
    if (lt > i) say(decode(xml.slice(i, lt)));
    if (xml.startsWith("<![CDATA[", lt)) {
      const end = xml.indexOf("]]>", lt + 9);
      if (end < 0) { complete = false; break; }
      say(xml.slice(lt + 9, end));
      i = end + 3;
      continue;
    }
    const closes = xml.startsWith("<!--", lt) ? "-->" : xml.startsWith("<?", lt) ? "?>" : "";
    if (closes) {
      const end = xml.indexOf(closes, lt + 2);
      if (end < 0) { complete = false; break; }
      i = end + closes.length;
      continue;
    }
    if (xml.startsWith("<!", lt)) return { root: null, skipped, complete: false }; // a document type: Moodle writes none
    const gt = tagEnd(xml, lt);
    if (gt < 0) { complete = false; break; }
    const inner = xml.slice(lt + 1, gt);
    i = gt + 1;
    if (inner[0] === "/") {
      const name = inner.slice(1).trim();
      let at = stack.length - 1;
      while (at > 0 && stack[at].name !== name) at--;
      if (at > 0) { while (stack.length > at) { stack.pop(); if (quiet) quiet--; } }
      continue;
    }
    const m = /^([A-Za-z_][A-Za-z0-9_:.-]*)([\s\S]*)$/.exec(inner);
    if (!m) continue;
    const alone = m[2].endsWith("/");
    const node = { name: m[1], attrs: m[2], text: "", kids: [] };
    if (!quiet && skip.includes(node.name)) { bump(skipped, node.name); if (!alone) { stack.push(node); quiet = 1; } continue; }
    if (!quiet) stack[stack.length - 1].kids.push(node);
    if (!alone) { stack.push(node); if (quiet) quiet++; }
  }
  if (stack.length > 1) complete = false;
  return { root, skipped, complete };
};
const kid = (node, name) => node.kids.find((k) => k.name === name);
const said = (node, name) => { const k = kid(node, name); return k ? k.text.trim() : ""; };
const attr = (attrs, name) => { const m = new RegExp(`(?:^|\\s)${name}\\s*=\\s*(?:"([^"]*)"|'([^']*)')`, "i").exec(attrs); return m ? decode(m[1] !== undefined ? m[1] : m[2]) : ""; };

// a name of Moodle's own (a kind of activity or question), or "unknown": it is shown in the summary
const nameOf = (s) => (/^[a-z][a-z0-9_]{0,39}$/.test(s) ? s : "unknown");
const NULL = "$@NULL@$"; // how Moodle writes an empty field
const val = (node, name) => { const v = said(node, name); return v === NULL ? "" : v; };
const field = (node, name) => { const k = kid(node, name); return k && k.text.trim() !== NULL ? k.text : ""; };
const kidsOf = (node, name) => { const holder = node && kid(node, name); return holder ? holder.kids : []; };
/** The one element a backup file is, or null. */
const rootOf = (xml, name) => { if (!xml) return null; const tree = parseXml(xml, PEOPLE); return (tree.root && kid(tree.root, name)) || null; };
/** Each <name ...>...</name> of a long file on its own, so a large one is never a tree as a whole. */
const eachPart = (xml, name, fn) => {
  let i = 0;
  while ((i = String(xml).indexOf(`<${name} `, i)) >= 0) {
    const end = xml.indexOf(`</${name}>`, i);
    if (end < 0) break;
    const tree = parseXml(xml.slice(i, end + name.length + 3), PEOPLE);
    if (tree.root && tree.root.kids[0]) fn(tree.root.kids[0]);
    i = end + 1;
  }
};

// wrappers that only carry a theme's layout: what they hold stands on its own
const WRAPPERS = ["div", "section", "article", "main", "header", "footer", "aside", "center", "font"];
const DROPPED = ["class", "style", "srcset", "sizes", "loading", "decoding", "fetchpriority", "align"];
/** A tag without what belongs to the old theme: classes and styles (a code sample keeps the one naming its language), data-*. */
const withoutTheme = (raw) => {
  const m = TAG_NAME.exec(raw);
  const name = m[2].toLowerCase();
  const drop = (name === "pre" || name === "code") && /\blang(?:uage)?-/i.test(attr(raw, "class")) ? DROPPED.filter((x) => x !== "class") : DROPPED;
  return raw.replace(/\s+([A-Za-z_:][A-Za-z0-9_:.-]*)(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'>]+))?/g, (a, n) => (drop.includes(n.toLowerCase()) || /^data-/i.test(n) || /^\s+id\s*=\s*["']yui_/i.test(a) ? "" : a));
};
/** Every tag of `html` through `fn(raw, name, closing)`, which answers what stands in its place. */
const eachTag = (html, fn) => {
  let out = "";
  let i = 0;
  while (i < html.length) {
    const lt = html.indexOf("<", i);
    if (lt < 0) { out += html.slice(i); break; }
    const m = TAG_NAME.exec(html.slice(lt + 1, lt + 65));
    const gt = m ? tagEnd(html, lt) : -1;
    if (gt < 0) { out += html.slice(i, lt + 1); i = lt + 1; continue; }
    out += html.slice(i, lt) + fn(html.slice(lt + 1, gt), m[2].toLowerCase(), m[1] === "/");
    i = gt + 1;
  }
  return out;
};

const BLOCK = ["address", "blockquote", "dd", "details", "dl", "dt", "fieldset", "figure", "figcaption", "form", "h1", "h2", "h3", "h4", "h5", "h6", "hr", "iframe", "li", "ol", "p", "pre", "table", "tbody", "td", "tfoot", "th", "thead", "tr", "ul", "summary", "caption", "colgroup", "col", "media-image", "video-player", "audio-player", "video", "audio", "script", "style"];
/**
 * Paragraphs for text that has none: a blank line starts a new one, and a single line break is kept when `breaks` is
 * true (Moodle's auto-format). Only text outside any block, or straight in a quote, is wrapped.
 */
const paragraphs = (html, breaks) => {
  let out = "";
  let run = "";
  const open = [];
  const loose = () => open.every((n) => n === "blockquote");
  const flush = () => {
    if (loose()) {
      for (const part of run.split(/\n[ \t]*\n\s*/)) {
        const p = part.trim();
        // nothing a reader would see: spaces, and empty tags a block drew its background with
        if (plain(p) === "" && !/<(?:img|input|svg|button|[a-z]+-)/i.test(p)) continue;
        out += `<p>${breaks ? p.replace(/(<br\s*\/?>)?[ \t]*\n/gi, "<br>\n") : p}</p>\n`;
      }
    } else out += run;
    run = "";
  };
  let i = 0;
  while (i < html.length) {
    const lt = html.indexOf("<", i);
    if (lt < 0) { run += html.slice(i); break; }
    run += html.slice(i, lt);
    const m = TAG_NAME.exec(html.slice(lt + 1, lt + 65));
    const gt = m ? tagEnd(html, lt) : -1;
    if (gt < 0) { run += "<"; i = lt + 1; continue; }
    const name = m[2].toLowerCase();
    const tag = html.slice(lt, gt + 1);
    i = gt + 1;
    if (!BLOCK.includes(name)) { run += tag; continue; }
    flush();
    if (m[1]) { const at = open.lastIndexOf(name); if (at >= 0) open.length = at; } else if (name !== "hr" && name !== "col" && !tag.endsWith("/>")) open.push(name);
    out += tag;
    if (loose()) out += "\n";
  }
  flush();
  return out.replace(/\n{2,}/g, "\n").trim();
};


/** The address of a YouTube or Vimeo video, else null. */
const videoOf = (value) => {
  const v = String(value).trim();
  const yt = /^(?:https?:)?\/\/(?:www\.|m\.)?(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:[^#\s]*&)?v=|embed\/|shorts\/|v\/)|youtu\.be\/)([A-Za-z0-9_-]{6,20})/i.exec(v);
  if (yt) return `https://www.youtube.com/watch?v=${yt[1]}`;
  const vimeo = /^(?:https?:)?\/\/(?:www\.|player\.)?vimeo\.com\/(?:video\/)?(\d{5,12})/i.exec(v);
  return vimeo ? `https://vimeo.com/${vimeo[1]}` : null;
};

// ---- files ----

/** files.xml as { "<context>/<component>/<area>/<item>": [{ hash, folder, name, main }] }, a person's files left out. */
const readFiles = (xml) => {
  const index = lookup();
  eachPart(xml || "", "file", (f) => {
    const [component, area, name, hash] = ["component", "filearea", "filename", "contenthash"].map((k) => val(f, k));
    if (name === "" || name === "." || !/^[0-9a-f]{40}$/.test(hash)) return;
    const areas = Object.prototype.hasOwnProperty.call(AREAS, component) ? AREAS[component] : [];
    if (!areas.includes(area)) return;
    // a question's files are named by the question or answer alone
    const context = component === "question" || component === "qtype_match" ? "*" : intOf(val(f, "contextid"));
    const key = `${context}/${component}/${area}/${intOf(val(f, "itemid"))}`;
    (index[key] || (index[key] = [])).push({ hash, folder: val(f, "filepath"), name, main: intOf(val(f, "sortorder")) > 0 });
  });
  return index;
};
/** The new site's path for a file of the backup, which joins the list core copies; null for a kind HAX does not take. */
const fileAt = (row, st) => {
  const source = `files/${row.hash.slice(0, 2)}/${row.hash}`;
  if (st.held && !st.held[source]) return null;
  // one file used in many places is stored once, under each name it has
  const known = `${row.hash}${row.folder}${row.name}`;
  const m = FILE_TYPES.exec(row.name);
  if (!m) {
    const ext = /\.([A-Za-z0-9]{0,5}[A-Za-z][A-Za-z0-9]{0,5})$/.exec(row.name);
    if (st.files[known] === undefined) bump(st.refused, ext ? ext[1].toLowerCase() : "unknown");
    st.files[known] = null;
    return null;
  }
  if (st.files[known] === undefined) {
    const parts = `${row.folder}/${row.name}`.split("/").map((x) => x.replace(/[^A-Za-z0-9._-]+/g, "-").replace(/^[.-]+/, "")).filter((x) => x !== "");
    let path = `files/${parts.join("/")}`;
    if (!FILE_TYPES.test(path) || parts[parts.length - 1] === m[1]) path = `files/${[...parts.slice(0, -1), `file${m[0]}`].join("/")}`;
    const dot = path.lastIndexOf(".");
    for (let i = 2, p = path; st.paths[path.toLowerCase()]; i++) path = `${p.slice(0, dot)}-${i}${p.slice(dot)}`;
    st.paths[path.toLowerCase()] = true;
    st.files[known] = path;
    st.list.push({ path, entry: source });
  }
  return st.files[known];
};
/** A file named from the content that owns `keys`: "@@PLUGINFILE@@/folder/a%20cat.png". */
const pluginFile = (rest, keys, st) => {
  const want = unescapePath(rest.replace(/[?#].*$/s, ""));
  for (const key of keys) for (const row of st.index[key] || []) if (`${row.folder}${row.name}` === want) return fileAt(row, st);
  return null;
};

// ---- links ----

// a link of the course to itself: $@PAGEVIEWBYID*12@$, with a second number for a part of it
const TOKEN = /^\$@([A-Z0-9_]+)(?:\*(\d{1,15}))?(?:\*(\d{1,15}))?@\$/;
/** Where a value of href, src or source goes now: an address, null to leave it as it is, or MISSING. */
const resolve = (value, keys, st) => {
  const v = value.trim();
  const own = /^@@PLUGINFILE@@(?:\/|%2F)/i.exec(v);
  const legacy = v.startsWith("$@FILEPHP@$");
  if (own || legacy) {
    const file = own ? pluginFile(`/${v.slice(own[0].length)}`, keys, st) : pluginFile(v.slice(11).split("$@SLASH@$").join("/").replace("$@FORCEDOWNLOAD@$", ""), [`${st.course.context}/course/legacy/0`], st);
    if (file) { st.links.files++; return file; }
    st.links.missingFiles++;
    return MISSING;
  }
  const m = TOKEN.exec(v);
  if (m) {
    const target = targetOf(m, v.slice(m[0].length), st);
    if (target) { st.links.pages++; return target.href; }
    st.links.unresolved++;
    return MISSING;
  }
  if (st.oldSite !== "" && v.replace(/^https?:/i, "").toLowerCase().startsWith(st.oldSite)) st.links.oldSite++;
  return null;
};
/** What a course link names: { href, title }, or null. */
const targetOf = (m, rest, st) => {
  const [, name, first, second] = m;
  const hash = /^#[^\s"<>]*/.exec(rest);
  if (name === "COURSEVIEWBYID") {
    const part = /(?:^|[?&;])(?:section|topic|week)=(\d{1,6})|^#section-(\d{1,6})/.exec(rest);
    return (part && st.sectionByNumber[intOf(part[1] !== undefined ? part[1] : part[2])]) || st.home;
  }
  if (name === "COURSESECTIONBYID") return st.sectionById[intOf(first)] || null;
  if (name === "BOOKVIEWBYIDCH" || name === "LESSONVIEWPAGE") { const part = st.parts[`${intOf(first)}/${intOf(second)}`]; if (part) return part; }
  if (/VIEWBYID(?:CH)?$|^LESSONVIEWPAGE$|^GLOSSARYSHOWENTRY$/.test(name)) { const page = st.pageOf[intOf(first)]; return page ? { href: `${page.href}${hash && !page.href.includes("#") ? hash[0] : ""}`, title: page.title } : null; }
  return null;
};

/** Images become media-image, players their HAX elements, and links and files go to where they are now. */
const relink = (html, keys, st) => {
  // an image that links to its own file is the image, opened larger; media-image does that itself
  html = html.replace(/<a\b[^<>]*\shref=(?:"([^"<>]*)"|'([^'<>]*)')[^<>]*>\s*(<img\b[^<>]*>)\s*<\/a>/gi, (m, a, b, img) => { const v = decode(a !== undefined ? a : b).trim().replace(/[?#].*$/s, ""); return /^@@PLUGINFILE@@/i.test(v) && IMAGE.test(v) ? img : m; });
  const image = (tag, caption) => {
    const src = attr(tag.slice(4), "src");
    const next = src === "" ? MISSING : resolve(src, keys, st);
    return next === MISSING ? "" : `<media-image source="${escAttr(next === null ? src : next)}" alt="${escAttr(attr(tag.slice(4), "alt"))}"${caption ? ` caption="${escAttr(caption)}"` : ""}></media-image>`;
  };
  html = html.replace(/<figure\b[^>]*>\s*(<img\b[^>]*>)\s*(?:<figcaption\b[^>]*>([\s\S]*?)<\/figcaption>\s*)?<\/figure>/gi, (m, img, words) => image(img, plain(words)));
  html = html.replace(/<img\b[^>]*>/gi, (img) => image(img, ""));
  html = html.replace(/<iframe\b[^>]*>(?:[\s\S]*?<\/iframe>)?/gi, (tag) => {
    const src = attr(tag.slice(7), "src");
    const video = videoOf(src);
    if (video) return `<video-player source="${escAttr(video)}"></video-player>`;
    return /^(?:\$@|@@)/.test(src.trim()) && resolve(src, keys, st) === MISSING ? `<a href="${MISSING}"></a>` : tag;
  });
  html = html.replace(/<(audio|video)\b([^>]*)>([\s\S]*?)<\/\1\s*>/gi, (m, kind, args, inner) => {
    const from = attr(args, "src") || attr((/<source\b([^>]*)>/i.exec(inner) || ["", ""])[1], "src");
    const next = from === "" ? MISSING : resolve(from, keys, st);
    return next === MISSING ? "" : `<${kind.toLowerCase()}-player source="${escAttr(videoOf(from) || (next === null ? from : next))}"></${kind.toLowerCase()}-player>`;
  });
  html = eachTag(html, (raw, name, closing) => {
    if (closing || name !== "a") return `<${raw}>`;
    const value = attr(raw, "href");
    const next = value === "" || value[0] === "#" ? null : resolve(value, keys, st);
    return next === null ? `<${raw}>` : `<${raw.replace(/(\shref\s*=\s*)(?:"[^"]*"|'[^']*')/i, () => ` href="${escAttr(next)}"`)}>`;
  });
  // a link with nowhere to go is its text
  html = html.replace(/<a\b[^<>]*\shref="#moodle-missing"[^<>]*>([\s\S]*?)<\/a\s*>/gi, "$1");
  // an address written out as text is the name of what it led to
  html = html.replace(/\$@[A-Z0-9_]+(?:\*\d{1,15}){0,2}@\$[^\s<"]*/g, (t) => { const target = targetOf(TOKEN.exec(t), "", st); return target ? escText(target.title) : ""; });
  return html.replace(/@@PLUGINFILE@@[^\s<"]*/g, () => { st.links.missingFiles++; return ""; });
};

const LOOSE = /<(?:p|div|ul|ol|table|h[1-6]|br|pre|blockquote)\b/i;
/**
 * A text field for the new site. `format` is Moodle's: 1 HTML, 0 its auto-format (HTML with line breaks kept), 2 plain
 * text, 4 Markdown, which stays as typed. `keys` are the file areas its files are in.
 */
const rich = (html, format, keys, st) => {
  let s = String(html ?? "").replace(/\r\n?/g, "\n");
  if (s.trim() === "") return "";
  if (format === 2 || format === 4) { if (format === 4) st.markdown++; s = escText(s); }
  s = cleanHtml(s, ["script", "style", "noscript", "template"], ["html", "head", "body", "meta", "title", "link", "base"], true);
  s = eachTag(s, (raw, name, closing) => (WRAPPERS.includes(name) ? "\n\n" : closing ? `<${raw}>` : `<${withoutTheme(raw)}>`));
  s = paragraphs(relink(s, keys, st), format !== 1 && !LOOSE.test(s));
  // an image or a player on a line of its own needs no paragraph around it
  s = s.replace(/<p>\s*((?:<(?:media-image|video-player|audio-player)\b[^>]*><\/(?:media-image|video-player|audio-player)>\s*)+)<\/p>/g, "$1");
  return s.replace(/<p>(?:\s|&nbsp;)*<\/p>\n?/g, "").trim();
};
/** A field of `node` with the format beside it. */
const richField = (node, name, keys, st) => rich(field(node, name), intOf(val(node, `${name}format`) || "1"), keys, st);

// ---- questions ----

const tagsOf = (node) => kidsOf(node, "tags").map((t) => ({ id: intOf(attr(t.attrs, "id")), name: plain(val(t, "name") || val(t, "rawname") || val(t, "tagname")).toLowerCase() }));
/** Every question of the bank: { byId, byEntry, byCategory, parents } with what conversion needs, not the XML. */
const readBank = (xml) => {
  const bank = { byId: lookup(), byEntry: lookup(), byCategory: lookup(), under: lookup(), count: 0 };
  const read = (q, category) => {
    const type = nameOf(val(q, "qtype"));
    const node = { id: intOf(attr(q.attrs, "id")), parent: intOf(val(q, "parent")), type, category, text: field(q, "questiontext"), format: intOf(val(q, "questiontextformat") || "1"), general: field(q, "generalfeedback"), tags: tagsOf(q), data: q.kids.find((k) => k.name === `plugin_qtype_${type}_question`) || null };
    if (!node.id) return null;
    bank.byId[node.id] = node;
    return node;
  };
  eachPart(xml || "", "question_category", (c) => {
    const category = intOf(attr(c.attrs, "id"));
    const list = bank.byCategory[category] || (bank.byCategory[category] = []);
    const up = intOf(val(c, "parent"));
    (bank.under[up] || (bank.under[up] = [])).push(category);
    // since Moodle 4 a question has versions; before that the category held the questions
    for (const q of kidsOf(c, "questions")) { const node = read(q, category); if (node && node.parent === 0) list.push(node); }
    for (const entry of kidsOf(c, "question_bank_entries")) {
      const versions = [];
      for (const v of kidsOf(entry, "question_version")) for (const q of kidsOf(v, "questions")) { const node = read(q, category); if (node) versions.push({ version: intOf(val(v, "version")), draft: val(v, "status") === "draft", node }); }
      versions.sort((a, b) => a.version - b.version);
      if (!versions.length) continue;
      const ready = versions.filter((v) => !v.draft);
      const newest = (ready.length ? ready : versions).pop();
      bank.byEntry[intOf(attr(entry.attrs, "id"))] = { newest: newest.node, versions };
      if (newest.node.parent === 0) list.push(newest.node);
    }
    bank.count += list.filter((q) => q.type !== "random").length;
  });
  return bank;
};
const on = (v) => v === true || v === 1 || v === "1" || v === "true";
const numberOf = (v) => (typeof v === "string" || typeof v === "number" ? intOf(v) : 0);
/** What a random slot draws from, as Moodle 4 writes it: { category, below, tags: names, ids: tag ids }, or null. */
const drawFrom = (json) => {
  let f;
  try { f = JSON.parse(json); } catch { return null; }
  if (!f || typeof f !== "object") return null;
  const filter = f.filter && typeof f.filter === "object" ? f.filter : null;
  if (filter) {
    const cat = filter.category && typeof filter.category === "object" ? filter.category : {};
    const options = cat.filteroptions && typeof cat.filteroptions === "object" ? cat.filteroptions : {};
    const values = Array.isArray(cat.values) ? cat.values : [];
    if (values.length !== 1) return null;
    const ids = filter.qtagids && typeof filter.qtagids === "object" && Array.isArray(filter.qtagids.values) ? filter.qtagids.values : [];
    return { category: numberOf(values[0]), below: on(options.includesubcategories), tags: [], ids: ids.map(numberOf) };
  }
  return { category: numberOf(f.questioncategoryid), below: on(f.includingsubcategories), tags: (Array.isArray(f.tags) ? f.tags : []).map((t) => plain((typeof t === "string" ? t : "").replace(/^\d+,/, "")).toLowerCase()), ids: [] };
};
/** The first question of a category (and those under it) with all the tags asked for that this quiz has not used. */
const draw = (from, bank, taken) => {
  const queue = from ? [from.category] : [];
  const seen = lookup();
  const fits = (q) => from.tags.every((name) => q.tags.some((t) => t.name === name)) && from.ids.every((id) => q.tags.some((t) => t.id === id));
  while (queue.length) {
    const c = queue.shift();
    if (seen[c]) continue;
    seen[c] = true;
    for (const q of bank.byCategory[c] || []) if (q.type !== "random" && q.type !== "description" && !taken[q.id] && fits(q)) return q;
    if (from.below) queue.push(...(bank.under[c] || []));
  }
  return null;
};

// a prompt with more than text is kept whole in the element's content slot
const RICH = /<(?:media-image|video-player|audio-player|iframe|table|ul|ol|pre|math|a|object|embed|h[1-6])\b/i;
const input = (value, correct) => `<input type="checkbox" value="${escAttr(value)}"${correct ? ' data-correct="true"' : ""}>`;
// a number as Moodle wrote it, without the zeros after its last digit; "" when it is no number
const numberText = (v) => { const s = String(v ?? "").trim().replace(/^\+/, "").replace(/,/g, "."); if (!/^-?(?:\d{1,15}(?:\.\d{0,15})?|\.\d{1,15})(?:[eE][+-]?\d{1,3})?$/.test(s)) return ""; const m = /^([^eE.]*)(\.\d*)?(.*)$/.exec(s); return `${m[1] === "" || m[1] === "-" ? `${m[1]}0` : m[1]}${(m[2] || "").replace(/\.?0*$/, "")}${m[3]}`; };
const fraction = (node) => { const v = val(node, "fraction"); return /^-?\d{1,9}(?:\.\d{1,9})?$/.test(v) ? Number(v) : 0; };
// an answer in a sentence with blanks may not hold what separates answers there
const wordFit = (w) => w !== "" && !/[[\]|~]/.test(w);
/** An answer people type: Moodle's * stands for any text, which HAX's question has no equal of; "\*" is a real one. */
const typed = (s) => { const t = plain(s); const bare = t.replace(/\\\*/g, ""); return bare.includes("*") ? "" : t.replace(/\\\*/g, "*"); };

/** One question as HAX markup: { html } when it became an element, { html, left: type } when only its text could come. */
const questionHtml = (q, st) => {
  const keys = (area) => [`*/question/${area}/${q.id}`];
  const promptHtml = rich(q.text, q.format, keys("questiontext"), st);
  const prompt = plain(promptHtml);
  const keep = { html: promptHtml.replace(/\{#\d{1,3}\}|\[\[\d{1,3}\]\]/g, "____"), left: q.type };
  if (q.type === "description") return { html: promptHtml, text: true };
  const data = q.data;
  if (!data) return keep;
  const answers = kidsOf(data, "answers").map((a) => ({ id: intOf(attr(a.attrs, "id")), raw: field(a, "answertext"), text: plain(field(a, "answertext")), rich: /<(?:img|video|audio|iframe|table)\b/i.test(field(a, "answertext")), points: fraction(a), feedback: field(a, "feedback") }));
  const best = answers.reduce((n, a) => Math.max(n, a.points), 0);
  const settings = data.kids.find((k) => ["multichoice", "matchoptions", "gapselect", "ddwtos", "ordering"].includes(k.name)) || kidsOf(data, "calculated_options")[0] || null;
  const general = rich(q.general, 1, keys("generalfeedback"), st);
  const both = (own) => [own, general].filter((x) => x !== "").join("\n");
  let good = settings ? rich(field(settings, "correctfeedback"), 1, keys("correctfeedback"), st) : "";
  let bad = settings ? rich(field(settings, "incorrectfeedback"), 1, keys("incorrectfeedback"), st) : "";
  const said1 = (a) => (a ? rich(a.feedback, 1, [`*/question/answerfeedback/${a.id}`], st) : "");
  if (q.type === "truefalse") { good = said1(answers.find((a) => a.points > 0)); bad = said1(answers.find((a) => a.points <= 0)); } else if (["shortanswer", "numerical"].includes(q.type)) { good = said1(answers.find((a) => best > 0 && a.points === best)); bad = said1(answers.find((a) => a.text === "*")); }
  good = both(good);
  bad = both(bad);
  const slots = `${RICH.test(promptHtml) ? `<div slot="content">${promptHtml}</div>` : ""}${good ? `<div slot="feedbackCorrect">${good}</div>` : ""}${bad ? `<div slot="feedbackIncorrect">${bad}</div>` : ""}`;
  const el = (tag, attrs, inner) => ({ html: `<${tag} question="${escAttr(prompt)}"${attrs}>${slots}${inner}</${tag}>` });
  const blanks = (statement, label) => ({ html: `<fill-in-the-blanks question="${label}" statement="${escAttr(statement)}">${slots}</fill-in-the-blanks>` });
  if (q.type === "multichoice") {
    const single = settings ? val(settings, "single") !== "0" : true;
    if (best <= 0 || answers.some((a) => a.text === "" || a.rich)) return keep;
    return el("multiple-choice", single ? " single-option" : "", answers.map((a) => input(a.text, single ? a.points === best : a.points > 0)).join(""));
  }
  if (q.type === "truefalse") {
    const options = kid(data, "truefalse");
    const pick = (name) => (options ? answers.find((a) => a.id === intOf(val(options, name))) : undefined);
    const yes = pick("trueanswer") || answers[0];
    const no = pick("falseanswer") || answers[1];
    if (!yes || !no || yes.points > 0 === no.points > 0) return keep;
    return el("true-false-question", "", input(yes.text || "True", yes.points > 0) + input(no.text || "False", no.points > 0));
  }
  if (q.type === "shortanswer") {
    const right = [...new Set(answers.filter((a) => best > 0 && a.points === best).map((a) => typed(a.raw)).filter((t) => t !== ""))];
    return right.length ? el("short-answer-question", "", right.map((t) => input(t, true)).join("")) : keep;
  }
  if (q.type === "numerical") {
    const right = answers.find((a) => best > 0 && a.points === best && numberText(a.text) !== "");
    if (!right) return keep;
    const record = kidsOf(data, "numerical_records").find((r) => intOf(val(r, "answer")) === right.id);
    return el("numeric-question", ` tolerance="${numberText(record ? val(record, "tolerance") : "") || "0"}" tolerance-type="absolute"`, input(numberText(right.text), true));
  }
  if (q.type === "match") {
    const pairs = kidsOf(data, "matches").map((m) => [plain(field(m, "questiontext")), plain(field(m, "answertext"))]).filter((p) => p[0] !== "" && p[1] !== "");
    return pairs.length ? el("matching-question", "", pairs.map(([a, b]) => `<input value="${escAttr(a)}" data-correct="true"><input value="${escAttr(b)}">`).join("")) : keep;
  }
  if (q.type === "ordering") {
    const order = answers.slice().sort((a, b) => a.points - b.points || a.id - b.id);
    return order.length > 1 && order.every((a) => a.text !== "" && !a.rich) ? el("sorting-question", "", order.map((a) => `<input value="${escAttr(a.text)}">`).join("")) : keep;
  }
  if (q.type === "gapselect" || q.type === "ddwtos") {
    // [[2]] is the second choice; the wrong ones offered with it are the others of its group
    const groups = answers.map((a) => { const m = /draggroup";(?:s:\d+:"|i:)(\d+)/.exec(a.feedback); return m ? m[1] : a.feedback.trim(); });
    let fits = answers.length > 0;
    let count = 0;
    const statement = prompt.replace(/\[\[(\d{1,3})\]\]/g, (m, n) => {
      const at = Number(n) - 1;
      count++;
      if (!answers[at] || !wordFit(answers[at].text)) { fits = false; return m; }
      return `[${[...new Set([answers[at].text, ...answers.filter((a, i) => groups[i] === groups[at]).map((a) => a.text)])].filter(wordFit).join("|")}]`;
    });
    return fits && count ? blanks(statement, "Choose the right words") : keep;
  }
  if (q.type === "multianswer") {
    // {#1} is the first of the questions it is made of
    const options = kid(data, "multianswer");
    const parts = (options ? val(options, "sequence") : "").split(",").map((x) => st.bank.byId[intOf(x)]);
    let fits = true;
    let count = 0;
    let pick = true;
    const statement = prompt.replace(/\{#(\d{1,3})\}/g, (m, n) => {
      const sub = parts[Number(n) - 1];
      const list = sub ? kidsOf(sub.data, "answers").map((a) => ({ raw: field(a, "answertext"), text: plain(field(a, "answertext")), points: fraction(a) })) : [];
      const top = list.reduce((x, a) => Math.max(x, a.points), 0);
      const right = list.filter((a) => top > 0 && a.points === top);
      let words = [];
      count++;
      if (sub && sub.type === "multichoice") words = [...right, ...list].map((a) => a.text);
      else if (sub && sub.type === "shortanswer") { words = right.map((a) => typed(a.raw)); pick = false; } else if (sub && sub.type === "numerical" && kidsOf(sub.data, "numerical_records").every((r) => ["", "0"].includes(numberText(val(r, "tolerance"))))) { words = right.map((a) => numberText(a.text)); pick = false; }
      if (!right.length || !words.length || !words.every(wordFit)) { fits = false; return m; }
      return `[${[...new Set(words)].join(sub.type === "multichoice" ? "|" : "~")}]`;
    });
    return fits && count ? blanks(statement, pick ? "Choose the right words" : "Fill in the blanks") : keep;
  }
  return keep;
};
/** A quiz's questions in their order, with its headings. */
const quizHtml = (quiz, st) => {
  const taken = lookup();
  const slots = kidsOf(quiz, "question_instances").map((s, i) => ({ node: s, slot: intOf(val(s, "slot")) || i + 1 }));
  // before Moodle 2.7 the order was a list of ids beside them
  const old = val(quiz, "questions").split(",").map(intOf).filter((x) => x > 0);
  if (old.length) for (const s of slots) { const at = old.indexOf(intOf(val(s.node, "questionid") || val(s.node, "question"))); if (at >= 0) s.slot = at + 1; }
  slots.sort((a, b) => a.slot - b.slot);
  const headings = lookup();
  for (const h of kidsOf(quiz, "sections")) headings[intOf(val(h, "firstslot"))] = plain(val(h, "heading"));
  const named = slots.map(({ node }) => {
    const ref = kid(node, "question_reference");
    if (ref) {
      const entry = st.bank.byEntry[intOf(val(ref, "questionbankentryid"))];
      const version = intOf(val(ref, "version"));
      const at = entry && version ? entry.versions.find((v) => v.version === version) : null;
      return entry ? (at ? at.node : entry.newest) : null;
    }
    return st.bank.byId[intOf(val(node, "questionid") || val(node, "question"))] || null;
  });
  for (const q of named) if (q) taken[q.id] = true;
  const out = [];
  slots.forEach(({ node, slot }, i) => {
    if (headings[slot]) out.push(`<h2>${escText(headings[slot])}</h2>`);
    let q = named[i];
    const set = kid(node, "question_set_reference");
    if (set || (q && q.type === "random")) {
      q = draw(set ? drawFrom(val(set, "filtercondition")) : { category: q.category, below: plain(q.text) === "1", tags: tagsOf(node).map((t) => t.name), ids: [] }, st.bank, taken);
      if (q) { taken[q.id] = true; st.questions.random++; } else { bump(st.questions.unconverted, "random"); return; }
    }
    if (!q) { st.questions.missing++; return; }
    st.usedQuestions[q.id] = true;
    const made = questionHtml(q, st);
    if (made.left) bump(st.questions.unconverted, made.left); else if (!made.text) st.questions.converted++;
    if (made.html) out.push(made.html);
  });
  return out.join("\n");
};
/** A question page of a lesson, its answers as a quiz's are. */
const lessonQuestion = (page, prompt, st) => {
  const type = { 1: "shortanswer", 2: "truefalse", 3: "multichoice" }[intOf(val(page, "qtype"))];
  const answers = kidsOf(page, "answers").map((a) => ({ raw: field(a, "answer_text"), text: plain(field(a, "answer_text")), right: Number(val(a, "score")) > 0 || (val(a, "score") === "0" && intOf(val(a, "grade")) > 0) })).filter((a) => a.text !== "" && !a.text.startsWith("@#wronganswer"));
  const left = { 5: "match", 8: "numerical", 10: "essay" }[intOf(val(page, "qtype"))] || type || "unknown";
  const right = answers.filter((a) => a.right);
  const words = right.map((a) => typed(a.raw)).filter((t) => t !== "");
  if (!type || !right.length || (type === "shortanswer" && !words.length)) { bump(st.questions.unconverted, left); return prompt; }
  st.questions.converted++;
  const many = intOf(val(page, "qoption")) > 0;
  const tag = type === "shortanswer" ? "short-answer-question" : "multiple-choice";
  const inner = type === "shortanswer" ? [...new Set(words)].map((t) => input(t, true)).join("") : answers.map((a) => input(a.text, many ? a.right : a === right[0])).join("");
  return `<${tag} question="${escAttr(plain(prompt))}"${type !== "shortanswer" && !many ? " single-option" : ""}>${RICH.test(prompt) ? `<div slot="content">${prompt}</div>` : ""}${inner}</${tag}>`;
};
/** A lesson's pages in the order they follow one another. */
const lessonPages = (lesson) => {
  const pages = kidsOf(lesson, "pages");
  const byId = lookup();
  for (const p of pages) byId[intOf(attr(p.attrs, "id"))] = p;
  const out = [];
  const seen = lookup();
  let at = pages.find((p) => intOf(val(p, "prevpageid")) === 0);
  while (at && !seen[intOf(attr(at.attrs, "id"))]) { seen[intOf(attr(at.attrs, "id"))] = true; out.push(at); at = byId[intOf(val(at, "nextpageid"))]; }
  for (const p of pages) if (!seen[intOf(attr(p.attrs, "id"))]) out.push(p);
  // the ends of branches and clusters hold nothing to read
  return out.filter((p) => ![21, 30, 31].includes(intOf(val(p, "qtype"))));
};

// ---- the course ----

/** Conditions on who may open something, or when: Moodle keeps them as JSON, and before 2.7 as fields and elements. */
const conditional = (node, name) => /"type"\s*:/.test(val(node, name)) || ["availablefrom", "availableuntil", "groupmembersonly"].some((k) => intOf(val(node, k)) > 0) || (node.name === "section" && intOf(val(node, "groupingid")) > 0) || node.kids.some((k) => /^availability(?:_info|_field)?$/.test(k.name) && k.kids.length > 0);

/** The backup as { info, sections, activities, ... }, or { error }. */
const readCourse = (texts) => {
  const manifest = rootOf(texts["moodle_backup.xml"], "moodle_backup");
  const info = manifest && kid(manifest, "information");
  if (!info) return { error: texts["moodle.xml"] !== undefined ? "the file is a backup from Moodle 1, which this importer does not read; restore it in a newer Moodle and back it up again" : "the file is not a Moodle backup (no moodle_backup.xml)" };
  const contents = kid(info, "contents");
  const course = rootOf(texts["course/course.xml"], "course");
  const settings = lookup();
  for (const s of kidsOf(info, "settings")) if (val(s, "level") === "root") settings[val(s, "name")] = val(s, "value");
  const sections = [];
  for (const s of kidsOf(contents, "sections")) {
    const dir = val(s, "directory");
    const node = rootOf(texts[`${dir}/section.xml`], "section");
    if (!node) continue;
    sections.push({ id: intOf(attr(node.attrs, "id")), number: intOf(val(node, "number")), title: plain(val(node, "name")), node, order: val(node, "sequence").split(",").map(intOf), hidden: val(node, "visible") === "0", held: conditional(node, "availabilityjson"), owner: val(node, "component") === "mod_subsection" ? intOf(val(node, "itemid")) : 0 });
  }
  sections.sort((a, b) => a.number - b.number || a.id - b.id);
  const activities = [];
  for (const a of kidsOf(contents, "activities")) {
    const mod = val(a, "modulename");
    const dir = val(a, "directory");
    const module = rootOf(texts[`${dir}/module.xml`], "module");
    const file = rootOf(texts[`${dir}/${mod}.xml`], "activity");
    const node = file ? kid(file, mod) : null;
    const id = intOf(val(a, "moduleid"));
    if (!id) continue;
    const tags = [];
    for (const t of module ? kidsOf(module, "tags") : []) { const name = plain(val(t, "rawname") || val(t, "name")); if (name !== "" && !tags.includes(name)) tags.push(name); }
    activities.push({ id, mod, section: intOf(val(a, "sectionid")), title: plain((node && val(node, "name")) || val(a, "title")), node, own: file ? intOf(attr(file.attrs, "id")) : 0, context: file ? intOf(attr(file.attrs, "contextid")) : 0, hidden: module ? val(module, "visible") === "0" : false, held: module ? conditional(module, "availability") : false, unlisted: module ? val(module, "visibleoncoursepage") === "0" : false, created: module ? intOf(val(module, "added")) : 0, updated: node ? intOf(val(node, "timemodified")) : 0, tags });
  }
  return {
    title: plain((course && val(course, "fullname")) || val(info, "original_course_fullname")), summary: course ? plain(field(course, "summary")) : "", context: intOf(course ? attr(course.attrs, "contextid") : val(info, "original_course_contextid")),
    format: (course && val(course, "format")) || val(info, "original_course_format"), release: /^[0-9.]{0,12}/.exec(val(info, "backup_release") || val(info, "moodle_release"))[0], wwwroot: val(info, "original_wwwroot"), people: settings.users === "1", sections, activities,
  };
};

export function convert(texts, name, include) {
  const course = readCourse(texts);
  if (course.error) return course;
  const want = (kind) => kind === "" || !include.length || include.includes(kind);
  // Moodle lists what its gzipped backups hold; one without the list is taken to hold what it names
  let held = null;
  if (texts[".ARCHIVE_INDEX"]) { held = lookup(); for (const line of texts[".ARCHIVE_INDEX"].split("\n")) held[line.split("\t")[0]] = true; }
  const st = {
    course, index: readFiles(texts["files.xml"]), held, files: lookup(), paths: lookup(), list: [], refused: lookup(), bank: want("quiz") ? readBank(texts["questions.xml"]) : readBank(""), usedQuestions: lookup(),
    questions: { converted: 0, unconverted: lookup(), random: 0, missing: 0 }, links: { pages: 0, files: 0, unresolved: 0, missingFiles: 0, oldSite: 0 }, markdown: 0,
    oldSite: course.wwwroot.replace(/^https?:/i, "").toLowerCase(), home: null, sectionById: lookup(), sectionByNumber: lookup(), pageOf: lookup(), parts: lookup(),
  };
  const counts = {};
  for (const k of KINDS) counts[k] = 0;
  const skipped = lookup();
  const bySection = lookup();
  for (const a of course.activities) {
    const known = Object.prototype.hasOwnProperty.call(MODULES, a.mod) && a.node;
    if (a.mod === "subsection" && a.node) { /* a section of its own, placed where this stands */ } else if (a.mod === "forum" && a.node && val(a.node, "type") === "news") { bump(skipped, "announcement"); continue; } else if (!known) { bump(skipped, nameOf(a.mod)); continue; } else if (MODULES[a.mod] !== "") counts[MODULES[a.mod]]++;
    (bySection[a.section] || (bySection[a.section] = [])).push(a);
  }
  // activities with no section of their own in the file: a backup of one activity
  const known = lookup();
  for (const s of course.sections) known[s.id] = true;
  const loose = course.activities.filter((a) => !known[a.section] && (bySection[a.section] || []).includes(a));
  if (loose.length) { course.sections.unshift({ id: -1, number: 0, title: "", node: null, order: [], hidden: false, held: false, owner: 0 }); bySection[-1] = loose; }

  const items = [];
  const work = []; // { item, make }: content is written last, once every page has its address
  const used = lookup();
  let truncated = false;
  let unpublished = 0;
  const under = lookup();
  const add = (title, parent, closed, a) => {
    if (items.length >= MAX_PAGES) { truncated = true; return null; }
    const own = slugify(title) || (a ? `${a.mod}-${a.id}` : "page");
    const slug0 = parent ? `${parent.slug}/${own}` : own;
    let slug = slug0;
    for (let i = 2; used[slug]; i++) slug = `${slug0}-${i}`;
    used[slug] = true;
    const place = parent ? parent.id : "";
    const item = { id: `item-${items.length + 1}`, title: title || "Untitled", slug, parent: parent ? parent.id : null, order: under[place] || 0, indent: parent ? parent.indent + 1 : 0, content: "<p></p>", metadata: { sourceType: "moodle" } };
    bump(under, place);
    if (closed) { item.metadata.published = false; unpublished++; }
    if (a) {
      item.metadata.moodle = { id: a.id, type: a.mod };
      if (a.created > 0) item.metadata.created = a.created;
      if (a.created > 0 && a.updated > a.created) item.metadata.updated = a.updated;
      if (a.unlisted && !closed) item.metadata.hideInMenu = true;
      if (a.tags.length) item.metadata.tags = a.tags;
    }
    items.push(item);
    return item;
  };
  const filesOf = (a, area) => (st.index[`${a.context}/mod_${a.mod}/${area}/0`] || []).slice().sort((x, y) => (y.main ? 1 : 0) - (x.main ? 1 : 0) || byText(`${x.folder}${x.name}`, `${y.folder}${y.name}`));
  const intro = (a) => richField(a.node, "intro", [`${a.context}/mod_${a.mod}/intro/0`], st);
  const fileHtml = (row, title) => {
    const path = fileAt(row, st);
    if (!path) return "";
    if (IMAGE.test(path)) return `<media-image source="${escAttr(path)}" alt="${escAttr(title)}"></media-image>`;
    if (/\.(?:mp4|webm|mov)$/i.test(path)) return `<video-player source="${escAttr(path)}"></video-player>`;
    if (/\.mp3$/i.test(path)) return `<audio-player source="${escAttr(path)}"></audio-player>`;
    return `<p><a href="${escAttr(path)}">${escText(title)}</a></p>`;
  };
  const listHtml = (rows) => { const li = rows.map((r) => { const path = fileAt(r, st); return path ? `<li><a href="${escAttr(path)}">${escText(`${r.folder.slice(1)}${r.name}`)}</a></li>` : ""; }).join(""); return li ? `<ul>${li}</ul>` : ""; };
  const join = (parts) => parts.filter((x) => x !== "").join("\n");
  /** What stands in the section's own page for a label, link, file or folder. */
  const inline = (a) => {
    if (a.mod === "label") return intro(a);
    if (a.mod === "url") { const url = val(a.node, "externalurl"); const video = videoOf(url); return join([video ? `<video-player source="${escAttr(video)}"></video-player>` : /^https?:\/\//i.test(url) ? `<p><a href="${escAttr(url)}">${escText(a.title || url)}</a></p>` : "", intro(a)]); }
    if (a.mod === "resource") { const row = filesOf(a, "content")[0]; return join([row ? fileHtml(row, a.title || row.name) : "", intro(a)]); }
    return join([`<h2>${escText(a.title)}</h2>`, intro(a), listHtml(filesOf(a, "content"))]);
  };
  const isInline = (a) => ["label", "url", "resource", "folder"].includes(a.mod);
  const place = (section, parent, closedAbove, first) => {
    const closed = closedAbove || section.hidden || section.held;
    const list = (bySection[section.id] || []).slice();
    const at = (a) => { const i = section.order.indexOf(a.id); return i < 0 ? 1e9 : i; };
    list.sort((a, b) => at(a) - at(b));
    const here = list.filter((a) => want(MODULES[a.mod] ?? ""));
    const summary = section.node ? plain(field(section.node, "summary")) !== "" || /<(?:img|video|audio|iframe)\b/i.test(field(section.node, "summary")) : false;
    if (!here.length && !summary && section.title === "") return;
    // the first section is what a course opens with, so it is the site's front page and carries the course's name
    const title = section.title || (first ? course.title || "Home" : `${course.format === "weeks" ? "Week" : "Section"} ${section.number}`);
    const page = add(title, parent, closed, null);
    if (!page) return;
    const target = { href: page.slug, title: page.title };
    st.sectionById[section.id] = target;
    if (st.sectionByNumber[section.number] === undefined) st.sectionByNumber[section.number] = target;
    if (!st.home) st.home = target;
    const shut = (a) => a.hidden || a.held;
    const open = here.filter((a) => isInline(a) && (closed || !shut(a)));
    const away = here.filter((a) => isInline(a) && !closed && shut(a));
    // a link to a file or an address goes straight to it
    for (const a of open) {
      const row = a.mod === "resource" ? filesOf(a, "content")[0] : null;
      const url = a.mod === "url" ? val(a.node, "externalurl") : "";
      const href = row ? fileAt(row, st) : /^https?:\/\//i.test(url) ? url : null;
      st.pageOf[a.id] = href ? { href, title: a.title || href } : target;
    }
    work.push({ item: page, make: () => join([section.node ? richField(section.node, "summary", [`${course.context}/course/section/${section.id}`], st) : "", ...open.map(inline)]) });
    for (const a of here) {
      if (isInline(a)) continue;
      if (a.mod === "subsection") { const sub = course.sections.find((s) => s.owner === a.own); if (sub) { if (sub.title === "") sub.title = a.title; place(sub, page, closed || shut(a), false); if (st.sectionById[sub.id]) st.pageOf[a.id] = st.sectionById[sub.id]; } continue; }
      activity(a, page, closed || shut(a));
    }
    // what students could not see is kept, on a page visitors do not
    if (away.length) { const kept = add(`Hidden: ${page.title}`, page, true, null); if (kept) { for (const a of away) st.pageOf[a.id] = { href: kept.slug, title: kept.title }; work.push({ item: kept, make: () => join(away.map(inline)) }); } }
  };
  const activity = (a, parent, closed) => {
    const page = add(a.title, parent, closed, a);
    if (!page) return;
    st.pageOf[a.id] = { href: page.slug, title: page.title };
    const child = (title, holder, shut, id) => { const c = add(title, holder, shut, null); if (c) st.parts[`${a.id}/${id}`] = { href: c.slug, title: c.title }; return c; };
    let make = () => intro(a);
    if (a.mod === "page") make = () => join([intro(a), richField(a.node, "content", [`${a.context}/mod_page/content/0`], st)]);
    else if (a.mod === "assign") make = () => join([intro(a), richField(a.node, "activity", [`${a.context}/mod_assign/activityattachment/0`], st), listHtml(filesOf(a, "introattachment"))]);
    else if (a.mod === "quiz") make = () => join([intro(a), quizHtml(a.node, st)]);
    // entries people added are theirs; the ones a teacher wrote are part of the course
    else if (a.mod === "glossary") make = () => join([intro(a), ...kidsOf(a.node, "entries").filter((e) => val(e, "teacherentry") === "1" && val(e, "approved") !== "0").sort((x, y) => byText(plain(val(x, "concept")).toLowerCase(), plain(val(y, "concept")).toLowerCase()) || intOf(attr(x.attrs, "id")) - intOf(attr(y.attrs, "id"))).map((e) => join([`<h2>${escText(plain(val(e, "concept")))}</h2>`, richField(e, "definition", [`${a.context}/mod_glossary/entry/${intOf(attr(e.attrs, "id"))}`], st)]))]);
    else if (a.mod === "book") {
      let chapter = null;
      for (const c of kidsOf(a.node, "chapters").slice().sort((x, y) => intOf(val(x, "pagenum")) - intOf(val(y, "pagenum")))) {
        const id = intOf(attr(c.attrs, "id"));
        const sub = val(c, "subchapter") === "1" && chapter;
        const p = child(plain(val(c, "title")), sub ? chapter : page, closed || val(c, "hidden") === "1", id);
        if (!p) break;
        if (!sub) chapter = p;
        work.push({ item: p, make: () => richField(c, "content", [`${a.context}/mod_book/chapter/${id}`], st) });
      }
    } else if (a.mod === "lesson") {
      for (const l of lessonPages(a.node)) {
        const id = intOf(attr(l.attrs, "id"));
        const p = child(plain(val(l, "title")), page, closed, id);
        if (!p) break;
        work.push({ item: p, make: () => { const text = rich(field(l, "contents"), intOf(val(l, "contentsformat") || "1"), [`${a.context}/mod_lesson/page_contents/${id}`], st); return intOf(val(l, "qtype")) === 20 ? text : lessonQuestion(l, text, st); } });
      }
    }
    work.push({ item: page, make });
  };
  const top = course.sections.filter((s) => !s.owner || !course.activities.some((a) => a.mod === "subsection" && a.own === s.owner));
  top.forEach((s, i) => place(s, null, false, i === 0 && s.number === 0));
  if (!items.length) return { error: "the backup has no pages to import" };

  for (const { item, make } of work) item.content = make() || "<p></p>";
  const files = st.list;
  const out = { title: course.title || String(name || "").replace(/\.mbz$/i, "").trim() || "Imported course", items };
  if (files.length) out.files = files;
  if (course.summary !== "") out.site = { description: course.summary };
  if (truncated) out.truncated = true;
  const spare = want("quiz") ? st.bank.count - Object.keys(st.usedQuestions).length : 0;
  out.stats = { release: course.release, kinds: counts, files: files.length, unpublished, links: st.links, questions: { converted: st.questions.converted, unconverted: sorted(st.questions.unconverted), random: st.questions.random, missing: st.questions.missing, unused: Math.max(0, spare) }, skipped: sorted(skipped), refused: sorted(st.refused) };
  if (st.markdown) out.stats.markdown = st.markdown;
  if (course.people) out.stats.people = true;
  return out;
}
const sorted = (map) => Object.fromEntries(Object.keys(map).sort(byText).map((k) => [k, map[k]]));

// ---- inspect: what convert would bring over, counted, with no page content ----

/** The imported pages' outline, titles only: [{ title, children? }], in the order convert lists them. */
const outlineOf = (items) => {
  const byId = lookup();
  const top = [];
  for (const it of items) {
    const node = { title: it.title };
    byId[it.id] = node;
    const parent = it.parent === null ? undefined : byId[it.parent];
    if (parent) (parent.children || (parent.children = [])).push(node); else top.push(node);
  }
  return top;
};

/** An import counted: { title, kinds: { <kind>: count (those present), files }, selectable, outline, warnings? }, or the error. */
export function inspectOf(out) {
  if (!out || out.error) return out;
  const s = out.stats;
  const kinds = {};
  for (const k of KINDS) if (s.kinds[k]) kinds[k] = s.kinds[k];
  kinds.files = s.files;
  const warnings = [];
  if (s.people) warnings.push("the backup holds details of people (names, submissions, posts, grades); none of them are imported");
  if (out.truncated) warnings.push(`only the first ${MAX_PAGES} pages are imported`);
  if (s.unpublished) warnings.push(`what was hidden from students, or open only to some of them or at some time, comes in unpublished: hidden from visitors, but still in the site's files, so delete what must stay secret (${s.unpublished})`);
  for (const [k, n] of Object.entries(s.skipped)) warnings.push(`not imported: ${k} (${n})`);
  if (s.questions.random) warnings.push(`questions a quiz drew at random are now the same for everyone, the first ones of their category (${s.questions.random})`);
  for (const [k, n] of Object.entries(s.questions.unconverted)) warnings.push(`not converted: question type ${k} (${n})`);
  if (s.questions.missing) warnings.push(`questions a quiz names are not in the backup (${s.questions.missing})`);
  if (s.questions.unused) warnings.push(`questions in the question bank that no quiz uses are left out (${s.questions.unused})`);
  for (const [k, n] of Object.entries(s.refused)) warnings.push(`files of a type HAX does not take: .${k} (${n})`);
  if (s.links.missingFiles) warnings.push(`files the course links to are missing (${s.links.missingFiles})`);
  if (s.links.unresolved) warnings.push(`links with nowhere to go become text (${s.links.unresolved})`);
  if (s.links.oldSite) warnings.push(`links that still go to the old site (${s.links.oldSite})`);
  if (s.markdown) warnings.push(`text written in Markdown stays as it was typed (${s.markdown})`);
  const result = { title: out.title, kinds, selectable: KINDS.filter((k) => s.kinds[k]), outline: outlineOf(out.items) };
  if (warnings.length) result.warnings = warnings;
  return result;
}

// the text files the course is in; nothing about people (users.xml, roles.xml, gradebook.xml, comments, logs) is opened
const MATCH = `^(?:\\.ARCHIVE_INDEX|moodle\\.xml|moodle_backup\\.xml|files\\.xml|questions\\.xml|course/course\\.xml|sections/[^/]+/section\\.xml|activities/[^/]+/(?:module|subsection|${Object.keys(MODULES).join("|")})\\.xml)$`;

/** convert and inspect: read the backup and convert it. */
async function runImport(ctx, input) {
  const f = input && Array.isArray(input.files) && input.files.length ? input.files[0] || {} : null;
  if (!f) return { error: "a Moodle backup (.mbz) is required" };
  const asked = Array.isArray(input.include) ? input.include : [];
  const include = asked.filter((k) => KINDS.includes(k));
  if (asked.length && !include.length) return { error: `include names no kind a backup has (${KINDS.join(", ")})` };
  let texts;
  // one call: a gzipped backup is read from its start each time
  try { texts = await ctx.archive.read(f, { match: MATCH, maxEntries: MAX_ENTRIES }); } catch (e) { return { error: `the file could not be read: ${e.message}` }; }
  return convert(texts, String(f.name || ""), include);
}

export default {
  contracts: {
    "import.platform": {
      /**
       * Implements contract import.platform, operation convert (dispatch: chosen).
       *
       * Turns a Moodle course backup into pages: each section a page, with its labels, links and files in it, and its pages, books, lessons, glossaries, assignments, forums and quizzes under it, in the course's order. Quiz questions become HAX question elements. What students could not see, or could only under conditions, comes in unpublished. Nothing people did in the course is read. The files the pages use are listed for core to copy from the backup.
       *
       * @param {object} ctx    Platform context (spec/13); archive.read reads the backup's XML, whether it is a gzipped tar or a zip.
       * @param {object} input  { files: [{ name, data (base64) } | { name, upload, size }], include?: [kinds] } with one .mbz.
       * @returns {Promise<object>}  { title, items, files?, site?, truncated?, stats } or { error }.
       */
      async convert(ctx, input) {
        return runImport(ctx, input);
      },
      /**
       * Implements contract import.platform, operation inspect.
       *
       * Converts the backup the same way convert does and counts what would come over: pages of each kind and files, the outline of titles, and what is left out or comes in unpublished, so a screen can show it before importing. No page content comes back.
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
