// Notion export importer (Node). Mirrored in src/php/Plugin.php; both return identical results.
// Reads the zip Notion makes (HTML, or Markdown & CSV) through ctx.archive as data. Pages are read into a tree and written
// out again as HTML and HAX elements of this file's own making, so nothing else in an export (styles, scripts, people's
// comments) can reach a site. Markdown goes through core's converter first.
const MAX_PAGES = 2000;
const MAX_ENTRIES = 50000;
// how deep pages stand in one another
const MAX_NESTING = 20;
// the zips Notion splits one export into
const MAX_PARTS = 50;
const FILE_TYPES = /\.(jpg|jpeg|png|gif|webp|mp4|webm|mov|mp3|pdf|csv|ppt|pptx|xls|xlsx|doc|docx|rtf|txt|vtt)$/i;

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
const NAMED = { amp: "&", lt: "<", gt: ">", quot: '"', apos: "'", nbsp: "\u00a0", hellip: "\u2026", ndash: "\u2013", mdash: "\u2014", lsquo: "\u2018", rsquo: "\u2019", ldquo: "\u201c", rdquo: "\u201d", copy: "\u00a9", reg: "\u00ae", trade: "\u2122", eacute: "\u00e9" };
/** Entities as text, one pass: the names above and numbers; anything else stays as written. */
const decode = (s) => String(s ?? "").replace(/&(?:#(\d{1,7})|#[xX]([0-9a-fA-F]{1,6})|([a-zA-Z]{2,8}));/g, (m, dec, hex, name) => {
  if (name !== undefined) return Object.prototype.hasOwnProperty.call(NAMED, name) ? NAMED[name] : m;
  const n = dec !== undefined ? parseInt(dec, 10) : parseInt(hex, 16);
  if (n === 0x85 || n === 0xfeff) return " ";
  return n < 9 || n > 0x10ffff || (n >= 0xd800 && n <= 0xdfff) ? m : String.fromCodePoint(n);
});
const escAttr = (v) => String(v ?? "").replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
const escText = (v) => String(v ?? "").replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
// a lookup by names out of the file, so one called "constructor" finds nothing it should not
const lookup = () => Object.create(null);
const bump = (map, key, n = 1) => { map[key] = (map[key] || 0) + n; };
// percent-decoding that leaves what is not valid UTF-8 as it was
const unescapePath = (p) => { try { return decodeURIComponent(p); } catch { return p; } };
/** The last part of a page's address: as HAXCMS.cleanTitle, without outer dashes; "" when nothing is left of it. */
const slugify = (s) => String(s).toLowerCase().replace(/[^a-z0-9_]+/g, "-").replace(/^-+/, "").replace(/-+$/, "").slice(0, 80);
const attr = (attrs, name) => { const m = new RegExp(`(?:^|\\s)${name}\\s*=\\s*(?:"([^"]*)"|'([^']*)')`, "i").exec(attrs); return m ? decode(m[1] !== undefined ? m[1] : m[2]) : ""; };

// ---- names in the archive ----

const ID = /^(.*?) ?([0-9a-f]{32})$/s;
const PAGE = /\.(md|html)$/i;
/** A file or folder name without the id Notion ends it with: { title, id } (id "" when it has none). */
const nameOf = (name) => { const s = name.trim(); const m = ID.exec(s); return m ? { title: m[1].trim(), id: m[2] } : { title: s, id: "" }; };
const dirOf = (path) => { const i = path.lastIndexOf("/"); return i < 0 ? "" : path.slice(0, i); };
const baseOf = (path) => path.slice(path.lastIndexOf("/") + 1);
/** A path without "." and ".." parts; "" when it climbs out of the archive. */
const normalize = (path) => {
  const out = [];
  for (const part of path.split("/")) {
    if (part === "" || part === ".") continue;
    if (part !== "..") out.push(part); else if (out.length) out.pop(); else return "";
  }
  return out.join("/");
};
// what a Mac's Finder and other tools add to a zip
const isNoise = (path) => path.split("/").some((part) => part === "__MACOSX" || part[0] === ".");
// titles in the order a person would file them: case aside, and "Week 2" before "Week 10"
const sortKey = (s) => s.toLowerCase().replace(/[0-9]{1,12}/g, (d) => d.padStart(12, "0"));
const byBytes = (a, b) => Buffer.compare(Buffer.from(a, "utf8"), Buffer.from(b, "utf8"));

// ---- HTML as a tree ----
// Only what `flow` and `inline` write comes out of it: known elements, with attributes made here. Whatever else a file
// holds (scripts, styles, handlers, classes) is never copied.

const VOID = ["area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "source", "track", "wbr"];
// elements that hold no text of the page: skipped to their end
const SKIPPED = ["script", "style", "noscript", "template", "textarea", "svg", "object", "title"];
const MAX_DEPTH = 100;
const newNode = (n, a) => ({ n, a, c: n === "" ? "" : ` ${attr(a, "class").toLowerCase()} `, t: "", k: [] });
const parseHtml = (s) => {
  const root = newNode("#root", "");
  const stack = [{ name: "#root", node: root }];
  const lower = s.replace(/[A-Z]/g, (c) => c.toLowerCase()); // ASCII only, so indexes line up with s
  const say = (t) => {
    if (t === "") return;
    const kids = stack[stack.length - 1].node.k;
    const last = kids[kids.length - 1];
    if (last && last.n === "") last.t += t; else { const node = newNode("", ""); node.t = t; kids.push(node); }
  };
  let i = 0;
  while (i < s.length) {
    const lt = s.indexOf("<", i);
    if (lt < 0) { say(s.slice(i)); break; }
    say(s.slice(i, lt));
    if (s.startsWith("<!--", lt)) { const end = s.indexOf("-->", lt + 4); i = end < 0 ? s.length : end + 3; continue; }
    if (s.startsWith("<!", lt) || s.startsWith("<?", lt)) { const end = s.indexOf(">", lt); i = end < 0 ? s.length : end + 1; continue; }
    const m = TAG_NAME.exec(s.slice(lt + 1, lt + 65));
    const gt = m ? tagEnd(s, lt) : -2;
    if (gt === -2) { say("&lt;"); i = lt + 1; continue; }
    if (gt < 0) break;
    const name = m[2].toLowerCase();
    i = gt + 1;
    if (m[1]) {
      let at = stack.length - 1;
      while (at > 0 && stack[at].name !== name) at--;
      if (at > 0) stack.length = at;
      continue;
    }
    const alone = s[gt - 1] === "/";
    if (SKIPPED.includes(name)) {
      if (alone) continue;
      const close = lower.indexOf(`</${name}`, i);
      const end = close < 0 ? -1 : s.indexOf(">", close);
      i = end < 0 ? s.length : end + 1;
      continue;
    }
    const node = newNode(name, s.slice(lt + 1 + name.length, alone ? gt - 1 : gt));
    const holder = stack[stack.length - 1].node;
    holder.k.push(node);
    // past the limit what is nested deeper stands beside it instead
    if (!alone && !VOID.includes(name)) stack.push({ name, node: stack.length > MAX_DEPTH ? holder : node });
  }
  return root;
};
const has = (node, name) => node.c.includes(` ${name} `);
/** The first element under `node` that `test` is true for, in document order, or null. */
const find = (node, test) => {
  for (const k of node.k) { if (test(k)) return k; const deep = find(k, test); if (deep) return deep; }
  return null;
};
const findAll = (node, test, out = []) => { for (const k of node.k) { if (test(k)) out.push(k); else findAll(k, test, out); } return out; };
const isIcon = (node) => / (?:[a-z-]*-)?icon /.test(node.c) || (node.n === "img" && (/ page-cover-image /.test(node.c) || /^https?:\/\/(?:www\.)?notion\.(?:so|com)\/icons\//i.test(attr(node.a, "src"))));
const isPeople = (node) => /[ -](?:comments?|discussions?)[ -]/.test(node.c);
const isMath = (node) => has(node, "katex") || has(node, "notion-text-equation-token") || has(node, "equation");
/** The formula of an equation, as the escaped text it is in the file. */
const texOf = (node) => { const a = find(node, (k) => k.n === "annotation"); return a ? rawText(a).trim() : ""; };
const rawText = (node) => (node.n === "" ? node.t : node.n === "br" ? "\n" : node.k.map(rawText).join(""));
const MATH = /\ue000([0-9]{1,6})\ue001/g;
/** What a person reads of a node, as plain text. */
const wordsOf = (node, st) => {
  const read = (k) => (k.n === "" ? decode(k.t) : isIcon(k) || isPeople(k) ? "" : isMath(k) ? decode(texOf(k)) : k.n === "br" ? " " : k.k.map(read).join(""));
  return read(node).replace(MATH, (m, n) => st.math[Number(n)] ?? "").replace(/[\s\u00a0]+/g, " ").trim();
};

/** The address of a YouTube or Vimeo video, else null. */
const videoOf = (value) => {
  const v = String(value).trim();
  const yt = /^(?:https?:)?\/\/(?:www\.|m\.)?(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:[^#\s]*&)?v=|embed\/|shorts\/|v\/)|youtu\.be\/)([A-Za-z0-9_-]{6,20})/i.exec(v);
  if (yt) return `https://www.youtube.com/watch?v=${yt[1]}`;
  const vimeo = /^(?:https?:)?\/\/(?:www\.|player\.)?vimeo\.com\/(?:video\/)?(\d{5,12})/i.exec(v);
  return vimeo ? `https://vimeo.com/${vimeo[1]}` : null;
};

// ---- files and links ----

/** The new site's path for a file of the archive, which joins the list core copies; null for a kind HAX does not take. */
const fileAt = (path, st) => {
  if (st.taken[path] !== undefined) return st.taken[path];
  const name = baseOf(path);
  const m = FILE_TYPES.exec(name);
  if (!m) {
    const ext = /\.([A-Za-z0-9]{0,5}[A-Za-z][A-Za-z0-9]{0,5})$/.exec(name);
    bump(st.refused, ext ? ext[1].toLowerCase() : "unknown");
    st.taken[path] = null;
    return null;
  }
  const clean = name.slice(0, name.length - m[0].length).replace(/[^A-Za-z0-9._-]+/g, "-").replace(/^[.-]+/, "").replace(/[.-]+$/, "").slice(0, 80) || "file";
  let out = `files/${clean}${m[0].toLowerCase()}`;
  for (let i = 2; st.paths[out.toLowerCase()]; i++) out = `files/${clean}-${i}${m[0].toLowerCase()}`;
  st.paths[out.toLowerCase()] = true;
  st.taken[path] = out;
  st.list.push({ path: out, ...st.files[path] });
  return out;
};
const unitHref = (unit) => { const at = unit && (unit.item || (unit.shownOn && unit.shownOn.item)); return at ? at.slug : null; };
/** The page or database an address of the export leads to, or null: { unit } or { file }. */
const targetOf = (value, dir, st) => {
  const v = value.trim();
  const online = /^(?:https?:\/\/(?:[a-z0-9-]+\.)*notion\.(?:so|site|com))?\/(?:[^?#]*[/-])?([0-9a-f]{32})(?:[?#].*)?$/is.exec(v);
  if (online) { const unit = st.byId[online[1].toLowerCase()]; return unit ? { unit } : null; }
  if (v === "" || /^(?:[a-z][a-z0-9+.-]*:|\/|#)/i.test(v)) return null;
  const clean = v.replace(/[?#].*$/s, "");
  // a name with percent signs of its own is written with them escaped, or, by some exports, as it is
  const named = [unescapePath(clean), clean];
  // an address starts from the page's folder; the ones in a CSV file start from a folder above it
  for (let from = dir; ; from = dirOf(from)) {
    for (const rest of named) {
      const path = normalize(`${from}/${rest}`);
      if (path === "") continue;
      const unit = /\.(?:md|html|csv)$/i.test(path) ? st.byPath[path.replace(/\.[a-z]+$/i, "")] : null;
      if (unit) return { unit };
      if (st.files[path]) return { file: path };
    }
    if (from === "") break;
  }
  const { id } = /\.(?:md|html|csv)$/i.test(clean) ? nameOf(baseOf(named[0]).replace(/\.[a-z]+$/i, "")) : { id: "" };
  return id !== "" && st.byId[id] ? { unit: st.byId[id] } : null;
};
/** Where a link goes now: an address, or null when it has nowhere to go (it is counted, and its text stays). */
const hrefOf = (value, page, st) => {
  const v = value.trim();
  if (v === "" || v[0] === "#") return null;
  const target = targetOf(v, page.dir, st);
  if (target && target.unit) { const href = unitHref(target.unit); if (href) { st.links.pages++; return href; } st.links.unresolved++; return null; }
  if (target) { const file = fileAt(target.file, st); if (file) st.links.files++; return file; }
  if (/^(?:https?:)?\/\//i.test(v)) { if (/^(?:https?:)?\/\/(?:[a-z0-9-]+\.)*notion\.(?:so|site)(?:\/|$)/i.test(v)) st.links.notion++; return v; }
  if (/^(?:mailto|tel):/i.test(v)) return v.endsWith(":") ? null : v;
  if (/^[^?#]*\.(?:md|html|csv)(?:[?#]|$)/i.test(v) || /^[a-z][a-z0-9+.-]*:|^\//i.test(v)) st.links.unresolved++; else st.links.missingFiles++;
  return null;
};
const extOf = (href) => { const m = /\.([a-z0-9]{2,5})$/i.exec(href.replace(/[?#].*$/s, "")); return m ? m[1].toLowerCase() : ""; };
const captionHtml = (caption) => (caption === "" ? "" : `<p>${escText(caption)}</p>`);
/** A picture, player or link for a file or an address standing on its own. */
const mediaHtml = (value, label, caption, page, st) => {
  const video = videoOf(value);
  if (video) return [`<video-player source="${escAttr(video)}"></video-player>`, captionHtml(caption)];
  const href = hrefOf(value, page, st);
  if (!href) return [captionHtml(caption || label)];
  const ext = extOf(href);
  if (["jpg", "jpeg", "png", "gif", "webp"].includes(ext)) { if (caption === "") st.silent++; return [`<media-image source="${escAttr(href)}" alt="${escAttr(caption)}"${caption ? ` caption="${escAttr(caption)}"` : ""}></media-image>`]; }
  if (["mp4", "webm", "mov"].includes(ext)) return [`<video-player source="${escAttr(href)}"></video-player>`, captionHtml(caption)];
  if (ext === "mp3") return [`<audio-player source="${escAttr(href)}"></audio-player>`, captionHtml(caption)];
  return [`<p><a href="${escAttr(href)}">${escText(label || href)}</a></p>`, captionHtml(caption)];
};
const imageHtml = (img, caption, page, st) => {
  const src = attr(img.a, "src");
  // an exported picture's alternative text is its file name when nobody wrote one
  let alt = attr(img.a, "alt").replace(MATH, (m, n) => st.math[Number(n)] ?? "").trim();
  const name = baseOf(unescapePath(src.replace(/[?#].*$/s, "")));
  if (alt === name || alt === src || alt === name.replace(/\.[a-z0-9]+$/i, "") || alt.toLowerCase() === "untitled") alt = "";
  const target = targetOf(src, page.dir, st);
  const href = target && target.file ? fileAt(target.file, st) : /^https?:\/\//i.test(src.trim()) ? src.trim() : null;
  if (!href) { if (!target) st.links.missingFiles++; return captionHtml(caption); }
  if (alt === "" && caption === "") st.silent++;
  return `<media-image source="${escAttr(href)}" alt="${escAttr(alt || caption)}"${caption ? ` caption="${escAttr(caption)}"` : ""}></media-image>`;
};

// ---- a page's content ----

const INLINE = { strong: "strong", b: "strong", em: "em", i: "em", del: "del", s: "del", strike: "del", u: "u", code: "code", sub: "sub", sup: "sup", kbd: "kbd", small: "small", q: "q", cite: "cite", abbr: "abbr" };
const BLOCK = ["address", "article", "aside", "audio", "blockquote", "body", "center", "dd", "details", "div", "dl", "dt", "figcaption", "figure", "footer", "form", "h1", "h2", "h3", "h4", "h5", "h6", "header", "hr", "html", "iframe", "img", "li", "main", "nav", "ol", "p", "pre", "section", "table", "ul", "video"];
const isBlock = (node) => (BLOCK.includes(node.n) && !isIcon(node) && !has(node, "checkbox")) || (node.n === "a" && (has(node, "bookmark") || (wordsBlank(node) && find(node, (k) => k.n === "img" && !isIcon(k)) !== null)));
const WRAPPERS = ["address", "article", "body", "center", "div", "footer", "form", "header", "html", "main", "section"];
// an element that only holds others: Notion puts one around nearly every block
const isWrapper = (node) => WRAPPERS.includes(node.n) && !isPeople(node) && !["callout", "column-list", "collection-content", "equation", "table_of_contents"].some((c) => has(node, c));
const wordsBlank = (node) => rawText(node).replace(/&nbsp;/g, " ").trim() === "";
const mathHtml = (tex, display) => (tex === "" ? "" : `<lrn-math${display ? ' mode="display"' : ""}>${tex}</lrn-math>`);
const textHtml = (t, st) => t.replace(MATH, (m, n) => mathHtml(escText(st.math[Number(n)] ?? ""), false));

/** Text and what may stand in a line of it. */
const inline = (nodes, page, st) => {
  let out = "";
  let last = null;
  for (const k of nodes) {
    if (k.n === "") { out += textHtml(/[\u2610\u2611] $/.test(out) ? k.t.replace(/^\s+/, "") : k.t, st); if (k.t.trim() !== "") last = null; continue; }
    if (isPeople(k)) { st.comments++; continue; }
    if (isIcon(k)) continue;
    // values picked from a list stand side by side with only a coloured background between them
    if (last && ((has(k, "selected-value") && has(last, "selected-value")) || (has(k, "user") && has(last, "user")))) out += ", ";
    last = k;
    if (isMath(k)) { out += mathHtml(texOf(k), false); continue; }
    if (k.n === "br") { out += "<br>"; continue; }
    if (has(k, "checkbox") || (k.n === "input" && attr(k.a, "type").toLowerCase() === "checkbox")) { out += `${has(k, "checkbox-on") || /(?:^|\s)checked(?:\s|=|$)/i.test(k.a) ? "\u2611" : "\u2610"} `; continue; }
    const inner = inline(k.k, page, st);
    if (k.n === "a") { const href = inner.trim() === "" ? null : hrefOf(attr(k.a, "href"), page, st); out += href ? `<a href="${escAttr(href)}">${inner}</a>` : inner; continue; }
    if (k.n === "time") { out += inner.replace(/^@/, ""); continue; }
    let tag = Object.prototype.hasOwnProperty.call(INLINE, k.n) ? INLINE[k.n] : "";
    if (k.n === "mark" && (!/ highlight-/.test(k.c) || /_background /.test(k.c))) tag = "mark";
    if (k.n === "span" && /border-bottom/i.test(attr(k.a, "style"))) tag = "u";
    out += tag !== "" && inner.trim() !== "" ? `<${tag}>${inner}</${tag}>` : inner;
  }
  return out;
};
const isSeen = (html) => /<(?:lrn-math|br)\b/.test(html) || /(?:^|>)\s*[^\s<]/.test(html.replace(/&nbsp;/g, " "));

const headingOf = (node) => {
  const m = /^h([1-6])$/.exec(node.n);
  if (m) return Number(m[1]);
  // a heading that opens and closes is a details element with a large summary
  const summary = node.n === "details" ? node.k.find((k) => k.n === "summary") : null;
  const size = summary ? /font-size:\s*(1\.875|1\.5|1\.25|1\.125)em/i.exec(attr(summary.a, "style")) : null;
  return size ? { "1.875": 1, "1.5": 2, "1.25": 3, "1.125": 4 }[size[1]] : 0;
};
const heading = (level, html, page) => { const n = Math.min(6, Math.max(2, level + page.shift)); return isSeen(html) ? `<h${n}>${html.trim()}</h${n}>` : ""; };

/** The columns of a layout, whose own wrappers may stand between. */
const columnsHtml = (node, page, st) => {
  const cols = findAll(node, (k) => has(k, "column")).map((k) => ({ width: Number((/width:\s*([0-9]{1,3}(?:\.[0-9]{1,6})?)%/i.exec(attr(k.a, "style")) || [0, 0])[1]), blocks: flow(k.k, true, page, st) })).filter((c) => c.blocks.length);
  if (cols.length < 2 || cols.length > 6) return cols.flatMap((c) => c.blocks);
  const total = cols.reduce((n, c) => n + c.width, 0);
  const share = cols.map((c) => (total > 0 ? c.width / total : 0));
  let layout = cols.map(() => "1").join("-");
  if (cols.length === 2 && total > 0) layout = share[0] > 0.7 ? "3-1" : share[0] > 0.58 ? "2-1" : share[0] < 0.3 ? "1-3" : share[0] < 0.42 ? "1-2" : layout;
  if (cols.length === 3) { const wide = share.findIndex((x) => x > 0.43); if (wide >= 0) layout = ["2-1-1", "1-2-1", "1-1-2"][wide]; }
  return [`<grid-plate layout="${layout}">${cols.map((c, i) => c.blocks.map((b) => b.replace(/^<([a-z0-9-]+)/, (m) => `${m} slot="col-${i + 1}"`)).join("")).join("")}</grid-plate>`];
};
/** A cell's content; chips, people, files and relations in it have nothing but space between them. */
const cellHtml = (cell, page, st) => {
  const kids = cell.k.filter((k) => k.n !== "" || k.t.trim() !== "");
  if (kids.length === 1 && has(kids[0], "checkbox")) return has(kids[0], "checkbox-on") ? "Yes" : "No"; // as the CSV has it
  if (kids.length > 1 && kids.every((k) => k.n === "span" || k.n === "a")) return kids.map((k) => inline([k], page, st).trim()).filter((x) => x !== "").join(", ");
  return flow(cell.k, false, page, st).join("");
};
const span = (cell) => ["colspan", "rowspan"].map((name) => { const v = attr(cell.a, name); return /^[1-9][0-9]?$/.test(v) && v !== "1" ? ` ${name}="${v}"` : ""; }).join("");
const tableHtml = (table, page, st) => {
  const head = [];
  const body = [];
  const top = findAll(table, (k) => k.n === "thead").flatMap((k) => findAll(k, (x) => x.n === "tr"));
  for (const tr of findAll(table, (k) => k.n === "tr")) {
    const cells = findAll(tr, (k) => k.n === "td" || k.n === "th");
    if (!cells.length) continue;
    const isHead = top.includes(tr) || (!body.length && !head.length && cells.every((c) => c.n === "th"));
    (isHead ? head : body).push(`<tr>${cells.map((c) => (isHead ? `<th scope="col"${span(c)}>` : c.n === "th" ? `<th scope="row"${span(c)}>` : `<td${span(c)}>`) + cellHtml(c, page, st) + (isHead || c.n === "th" ? "</th>" : "</td>")).join("")}</tr>`);
  }
  if (!head.length && !body.length) return "";
  return `<table>${head.length ? `<thead>${head.join("")}</thead>` : ""}${body.length ? `<tbody>${body.join("")}</tbody>` : ""}</table>`;
};
const captionOf = (node, st) => { const c = node.k.find((k) => k.n === "figcaption"); return c ? wordsOf(c, st) : ""; };
/** A callout: its icon, when it is a character, starts its first line. */
const callout = (kids, page, st) => {
  const mark = kids.length > 1 && kids[0].n === "div" ? find(kids[0], isIcon) : null;
  const first = mark !== null;
  const icon = mark ? clip(decode(rawText(mark))) : "";
  const blocks = flow(first ? kids.slice(1) : kids, true, page, st);
  if (icon !== "") { if (blocks.length && blocks[0].startsWith("<p>")) blocks[0] = `<p>${escText(icon)} ${blocks[0].slice(3)}`; else blocks.unshift(`<p>${escText(icon)}</p>`); }
  return blocks.length ? [`<stop-note status="note">${blocks.join("")}</stop-note>`] : [];
};
/** A database whose table stands in a page because it has no pages of its own: its table, once; else null. */
const shownHere = (value, page, st) => {
  const target = targetOf(value, page.dir, st);
  const unit = target ? target.unit : null;
  if (!unit || unit.shownOn !== page || unit.shown) return null;
  unit.shown = true;
  return [unit.title === "" ? "" : `<p><strong>${escText(unit.title)}</strong></p>`, databaseTable(unit, page, st)];
};
/** The only link of a paragraph or figure, when it holds nothing else a person sees. */
const loneLink = (node) => { const kids = node.k.filter((k) => k.n !== "" || k.t.trim() !== ""); return kids.length === 1 && kids[0].n === "a" ? kids[0] : null; };

const block = (node, page, st) => {
  const n = node.n;
  if (isPeople(node)) { st.comments++; return []; }
  if (has(node, "table_of_contents")) return []; // the site has its own
  if (has(node, "equation")) return [mathHtml(texOf(node), true)];
  if (has(node, "column-list")) return columnsHtml(node, page, st);
  const level = headingOf(node);
  if (level && n !== "details") return [heading(level, inline(node.k, page, st), page)];
  if (n === "p") {
    const lone = loneLink(node);
    if (lone && !find(lone, (k) => k.n === "img")) {
      const value = attr(lone.a, "href");
      const table = shownHere(value, page, st);
      if (table) return table;
      const label = wordsOf(lone, st);
      const target = targetOf(value, page.dir, st);
      if ((target && target.file) || (videoOf(value) && label === value.trim())) return mediaHtml(value, label, "", page, st);
    }
    const words = wordsOf(node, st);
    const only = /^\s*\ue000([0-9]{1,6})\ue001\s*$/.exec(rawText(node));
    if (only && st.display[Number(only[1])]) return [mathHtml(escText(st.math[Number(only[1])]), true)];
    return words === "" && !find(node, isBlock) && !find(node, isMath) ? [] : flow(node.k, true, page, st);
  }
  if (n === "hr") return ["<hr>"];
  if (n === "pre") {
    const code = find(node, (k) => k.n === "code") || node;
    const lang = /(?:^|\s)lang(?:uage)?-([A-Za-z0-9+#.-]+)$/.exec(attr(code.a, "class").trim());
    const text = rawText(node).replace(/^\n/, "").trimEnd();
    return text.trim() === "" ? [] : [`<pre><code${lang ? ` class="language-${escAttr(lang[1].toLowerCase())}"` : ""}>${text}</code></pre>`];
  }
  if (n === "blockquote") { const inner = flow(node.k, true, page, st).join(""); return inner === "" ? [] : [`<blockquote>${inner}</blockquote>`]; }
  if (n === "table") return [tableHtml(node, page, st)];
  if (n === "details") {
    const summary = node.k.find((k) => k.n === "summary");
    const rest = flow(node.k.filter((k) => k !== summary), true, page, st);
    if (level) return [heading(level, inline(summary.k, page, st), page), ...rest];
    const title = summary ? wordsOf(summary, st) : "";
    if (!rest.length) return [captionHtml(title)];
    return [`<a11y-collapse heading="${escAttr(title || "Details")}" heading-button>${rest.join("")}</a11y-collapse>`];
  }
  if (n === "aside" || has(node, "callout")) return callout(node.k.filter((k) => k.n !== "" || k.t.trim() !== ""), page, st);
  if (n === "img") return [imageHtml(node, "", page, st)];
  if (n === "video" || n === "audio") { const from = attr(node.a, "src") || attr((find(node, (k) => k.n === "source") || node).a, "src"); return from === "" ? [] : mediaHtml(from, "", "", page, st); }
  if (n === "iframe") { const src = attr(node.a, "src"); return /^https?:\/\//i.test(src.trim()) ? mediaHtml(src, src, "", page, st) : []; }
  if (n === "a" || (n === "figure" && find(node, (k) => has(k, "bookmark")))) {
    const link = n === "a" ? node : find(node, (k) => has(k, "bookmark"));
    const image = n === "a" ? find(node, (k) => k.n === "img" && !isIcon(k)) : null;
    if (image && !has(link, "bookmark")) return [imageHtml(image, "", page, st)];
    const [title, about] = ["bookmark-title", "bookmark-description"].map((name) => { const at = find(link, (k) => has(k, name)); return at ? wordsOf(at, st) : ""; });
    const value = attr(link.a, "href");
    return [...mediaHtml(value, title || value.trim(), "", page, st), captionHtml(about), captionHtml(n === "figure" ? captionOf(node, st) : "")];
  }
  if (n === "figure") {
    const caption = captionOf(node, st);
    const image = find(node, (k) => k.n === "img" && !isIcon(k));
    if (image) return [imageHtml(image, caption, page, st)];
    const link = find(node, (k) => k.n === "a");
    if (link) {
      const value = attr(link.a, "href");
      const label = wordsOf(link, st);
      const target = targetOf(value, page.dir, st);
      if (target && target.unit) return shownHere(value, page, st) || [`<p>${inline([link], page, st)}</p>`, captionHtml(caption)];
      return mediaHtml(value, label, caption, page, st);
    }
    return [...flow(node.k.filter((k) => k.n !== "figcaption"), true, page, st), captionHtml(caption)];
  }
  if (has(node, "collection-content")) {
    // a database shown in a page: its name, then its table, or a link to the file it was saved as
    const title = find(node, (k) => has(k, "collection-title"));
    const table = find(node, (k) => k.n === "table");
    const link = table ? null : find(node, (k) => k.n === "a");
    const shown = link ? shownHere(attr(link.a, "href"), page, st) : null;
    if (shown) return shown;
    const name = title ? wordsOf(title, st) : "";
    return [name === "" ? "" : `<p><strong>${escText(name)}</strong></p>`, table ? tableHtml(table, page, st) : link ? `<p>${inline([link], page, st)}</p>` : ""];
  }
  return flow(node.k, true, page, st);
};

/** One list item, or a to-do with its box. */
const listItem = (li, page, st) => {
  let html = flow(li.k, false, page, st).join("");
  if (page.md) html = html.replace(/^(\s*(?:<p>)?)\[([ xX])\]\s+/, (m, before, x) => `${before}${x === " " ? "\u2610" : "\u2611"} `);
  return html.trim() === "" ? "" : `<li>${html}</li>`;
};
/**
 * The blocks in `nodes`, each one element (or, with `wrap` false, as in a list item or a cell, text as well). Text
 * between blocks becomes a paragraph. Notion writes every list item as a list of its own, so lists that follow one
 * another are one.
 */
const flow = (nodes, wrap, page, st) => {
  const out = [];
  let run = [];
  let list = null;
  const endList = () => { if (list && list.items.length) out.push(`<${list.n}${list.n === "ol" && list.start !== 1 ? ` start="${list.start}"` : ""}>${list.items.join("")}</${list.n}>`); list = null; };
  const endRun = () => {
    if (!run.length) return;
    const html = inline(run, page, st).replace(/^(?:\s|<br>)+|(?<!\s|<br>)(?:\s|<br>)+$/g, "");
    run = [];
    if (!isSeen(html)) return;
    endList();
    out.push(wrap || out.length ? `<p>${html}</p>` : html);
  };
  const walk = (kids) => {
    for (const k of kids) {
      if (!isBlock(k)) {
        // an inline element with a block in it (a link around a picture and words, say) is opened up
        if (k.n !== "" && !isMath(k) && !isPeople(k) && find(k, isBlock)) { walk(k.k); continue; }
        run.push(k);
        continue;
      }
      endRun();
      if (isWrapper(k)) { walk(k.k); endRun(); continue; }
      if (k.n === "ul" || k.n === "ol") {
        const items = findAll(k, (x) => x.n === "li");
        if (has(k, "toggle")) { endList(); for (const li of items) out.push(...flow(li.k, true, page, st)); continue; }
        const start = k.n === "ol" ? Number((/^[0-9]{1,6}$/.exec(attr(k.a, "start")) || [1])[0]) : 1;
        const kind = k.n + (/ (bulleted|numbered|to-do)-list /.exec(k.c) || ["", ""])[1];
        const goesOn = list && kind !== k.n && list.kind === kind && (k.n === "ul" || start === list.next);
        if (!goesOn) { endList(); list = { n: k.n, kind, start, next: start, items: [] }; }
        for (const li of items) { const html = listItem(li, page, st); list.next++; if (html !== "") list.items.push(html); }
        continue;
      }
      endList();
      out.push(...block(k, page, st));
    }
  };
  walk(nodes);
  endRun();
  endList();
  return out.filter((x) => x !== "");
};
const levelsIn = (node, least = 7) => { for (const k of node.k) { const level = headingOf(k); if (level) least = Math.min(least, level); least = levelsIn(k, least); } return least; };
/** A page's content below its title. The largest heading it uses becomes h2, since its title is the h1. */
const contentHtml = (root, page, st) => { page.shift = levelsIn(root) === 1 ? 1 : 0; return flow(root.k, true, page, st).join("\n"); };

// ---- Markdown ----

/**
 * Markdown made ready for core's converter: callouts get the blank lines that let what is in them be read as Markdown,
 * and formulas are set aside (st.math) so their underscores and backslashes stay. Code is left as it is.
 */
const readyMarkdown = (text, st) => {
  const out = [];
  let fence = "";
  let math = null;
  const keep = (tex, display) => { st.math.push(tex); st.display.push(display); return `\ue000${st.math.length - 1}\ue001`; };
  for (const line of text.split("\n")) {
    const bare = line.trim();
    const mark = /^(`{3,}|~{3,})/.exec(bare);
    if (math === null && mark && (fence === "" || (mark[1][0] === fence[0] && mark[1].length >= fence.length && bare === mark[1]))) { fence = fence === "" ? mark[1] : ""; out.push(line); continue; }
    if (fence !== "") { out.push(line); continue; }
    const indent = /^[ \t]*/.exec(line)[0];
    if (math !== null) { if (bare === "$$") { out.push("", indent + keep(math.join("\n").trim(), true), ""); math = null; } else math.push(line); continue; }
    if (bare === "$$") { math = []; continue; }
    const whole = /^\$\$([^$]+)\$\$$/.exec(bare);
    if (whole) { out.push("", indent + keep(whole[1].trim(), true), ""); continue; }
    if (/^<\/?aside>$/i.test(bare)) { out.push("", line, ""); continue; }
    out.push(line.split(/(`+[^`]+`+)/).map((part, i) => (i % 2 ? part : part.replace(/(?<![\\$0-9A-Za-z])\$(?![\s$])([^$\n]{1,500}?)(?<![\s\\])\$(?![0-9A-Za-z$])/g, (m, tex) => (/[\\^_{}=]/.test(tex) && !tex.includes("](") ? keep(tex, false) : m)))).join(""));
  }
  if (math !== null) out.push("$$", ...math);
  return out.join("\n");
};
async function markdown(ctx, text) {
  if (text.trim() === "") return "";
  const r = await ctx.contracts.call("import.file", "convert", { name: "page.md", data: Buffer.from(`\n${text}`, "utf8").toString("base64") });
  if (!r || typeof r.html !== "string") throw new Error(`markdown could not be converted: ${(r && r.error) || "no result"}`);
  return r.html;
}

// ---- databases ----

/** A CSV file as rows of cells; a quoted cell may hold line breaks. */
const readCsv = (text) => {
  const rows = [];
  let row = [];
  let cell = "";
  let i = 0;
  while (i < text.length) {
    const c = text[i];
    if (c === '"' && cell === "") {
      let end = i + 1;
      for (;;) { end = text.indexOf('"', end); if (end < 0) end = text.length; if (text[end + 1] === '"' && end < text.length) { end += 2; continue; } break; }
      cell = text.slice(i + 1, end).split('""').join('"');
      i = end + 1;
      while (i < text.length && text[i] !== "," && text[i] !== "\n") { cell += text[i]; i++; }
      continue;
    }
    if (c === "," || c === "\n") { row.push(cell.trim()); cell = ""; if (c === "\n") { rows.push(row); row = []; } i++; continue; }
    let end = i;
    while (end < text.length && text[end] !== "," && text[end] !== "\n") end++;
    cell += text.slice(i, end);
    i = end;
  }
  if (cell !== "" || row.length) { row.push(cell.trim()); rows.push(row); }
  return rows.filter((r) => r.some((x) => x !== ""));
};
/** A property as the export writes it in a CSV cell or above a page: relations, files and addresses become links. */
const valueHtml = (value, page, st) => {
  const v = value.trim();
  if (v === "") return "";
  if (/^https?:\/\/[^\s"<>]+$/i.test(v)) { const href = hrefOf(v, page, st); return href ? `<a href="${escAttr(href)}">${escText(v)}</a>` : escText(v); }
  const link = (address, label) => { const href = hrefOf(address, page, st); return href ? `<a href="${escAttr(href)}">${escText(label)}</a>` : escText(label); };
  const related = /(?:^|, )([^\n]+?) \((\S+?\.(?:md|html|csv))\)(?=, |$)/g;
  const found = [...v.matchAll(related)];
  if (found.length && v.replace(related, "").trim() === "") return found.map((m) => link(m[2], m[1])).join(", ");
  const parts = v.split(/, ?/);
  const files = parts.map((x) => { const t = targetOf(x, page.dir, st); return t && t.file ? x : null; });
  if (files.every((x) => x !== null)) return files.map((x) => link(x, baseOf(unescapePath(x)))).join(", ");
  return escText(v).split("\n").join("<br>");
};
const databaseTable = (unit, page, st) => {
  const db = unit.db;
  if (!db || !db.head.length) return "";
  const from = { dir: unit.dir };
  const pages = lookup();
  for (const u of unit.kids) (pages[u.title] || (pages[u.title] = [])).push(u);
  const row = (cells) => `<tr>${db.columns.map((at, n) => {
    const v = cells[at] ?? "";
    const own = n === 0 && pages[clip(v)] ? pages[clip(v)].shift() : null;
    const href = own ? unitHref(own) : null;
    const html = href ? `<a href="${escAttr(href)}">${escText(v || own.title)}</a>` : valueHtml(v, from, st);
    return n === 0 ? `<th scope="row">${html}</th>` : `<td>${html}</td>`;
  }).join("")}</tr>`;
  return `<table><thead><tr>${db.columns.map((at) => `<th scope="col">${escText(db.head[at])}</th>`).join("")}</tr></thead>${db.rows.length ? `<tbody>${db.rows.map(row).join("")}</tbody>` : ""}</table>`;
};

const MONTHS = ["january", "february", "march", "april", "may", "june", "july", "august", "september", "october", "november", "december"];
/** A time as Notion writes it ("March 1, 2024 3:04 PM", or a date in digits), in seconds; 0 when it is none. */
const timeOf = (value) => {
  const v = value.trim().replace(/^@/, "");
  let m = /^([0-9]{4})-([0-9]{2})-([0-9]{2})(?:[T ]([0-9]{2}):([0-9]{2}))?/.exec(v);
  let at = m ? [Number(m[1]), Number(m[2]), Number(m[3]), Number(m[4] ?? 0), Number(m[5] ?? 0)] : null;
  if (!at && (m = /^([A-Za-z]{3,9}) ([0-9]{1,2}), ([0-9]{4})(?:,? ([0-9]{1,2}):([0-9]{2})(?: ?([AaPp])[Mm])?)?/.exec(v))) {
    const month = MONTHS.indexOf(m[1].toLowerCase()) + 1;
    const half = (m[6] ?? "").toLowerCase();
    at = [Number(m[3]), month, Number(m[2]), half === "" ? Number(m[4] ?? 0) : (Number(m[4]) % 12) + (half === "p" ? 12 : 0), Number(m[5] ?? 0)];
  }
  if (!at || at[0] < 1970 || at[0] > 2200 || at[1] < 1 || at[1] > 12 || at[2] < 1 || at[2] > 31 || at[3] > 23 || at[4] > 59) return 0;
  return Date.UTC(at[0], at[1] - 1, at[2], at[3], at[4]) / 1000;
};
const CREATED = /^(?:created|created time|created at|date created)$/i;
const EDITED = /^(?:edited|last edited|last edited time|edited at|updated at)$/i;
const BY = /^(?:created by|last edited by|edited by)$/i;
/** The properties of a page: dates and tags for its metadata, and a table of them for its content. */
const propertiesHtml = (rows, page) => {
  const out = [];
  for (const { name, type, value, html } of rows) {
    const kind = type || (CREATED.test(name) ? "created_time" : EDITED.test(name) ? "last_edited_time" : BY.test(name) ? "created_by" : "");
    if (kind === "created_by" || kind === "last_edited_by") continue;
    const time = kind === "created_time" || kind === "last_edited_time" ? timeOf(value) : 0;
    if (time > 0) { page.meta[kind === "created_time" ? "created" : "updated"] = time; continue; }
    if (/^tags?$/i.test(name)) page.meta.tags = value.split(",").map((x) => x.trim()).filter((x, i, all) => x !== "" && all.indexOf(x) === i);
    if (html !== "") out.push(`<tr><th scope="row">${escText(name)}</th><td>${html}</td></tr>`);
  }
  return out.length ? `<table><tbody>${out.join("")}</tbody></table>` : "";
};

// ---- the export ----

const clip = (s) => s.replace(/[\s\u00a0]+/g, " ").trim();
const clean = (s) => String(s).replace(/\r\n?/g, "\n").replace(/[\u0085\ufeff]/g, " ").replace(/[\ue000\ue001]/g, "");
const dashed = (id) => `${id.slice(0, 8)}-${id.slice(8, 12)}-${id.slice(12, 16)}-${id.slice(16, 20)}-${id.slice(20)}`;
const FORMAT = "in Notion, choose Export, then HTML or Markdown & CSV";

/** The pages and databases of the export, in a tree: { roots, units }, or { error }. */
const readExport = (texts, files, st) => {
  const units = [];
  const paths = Object.keys(texts).filter((p) => !isNoise(p)).sort(byBytes);
  const named = paths.some((p) => ID.test(baseOf(p).replace(/(?:_all)?\.[a-z]+$/i, "")));
  const isPage = (p) => PAGE.test(p) && baseOf(p) !== "index.html" && (named ? ID.test(baseOf(p).replace(PAGE, "")) : /\.html$/i.test(p) && /class="page-(?:body|title)"/.test(texts[p]));
  const isData = (p) => /\.csv$/i.test(p) && ID.test(baseOf(p).replace(/(?:_all)?\.csv$/i, ""));
  const unitAt = (path) => {
    const base = path.replace(/(?:_all)?\.[a-z]+$/i, "");
    if (st.byPath[base]) return st.byPath[base];
    const { title, id } = nameOf(baseOf(base));
    const unit = { base, dir: dirOf(base), title: clip(title), id, text: "", md: false, data: "", all: "", db: null, tree: null, parent: null, kids: [], item: null, shownOn: null, shown: false, meta: {}, shift: 0, about: "", props: "", rank: lookup() };
    st.byPath[base] = unit;
    if (id !== "" && !st.byId[id]) st.byId[id] = unit;
    units.push(unit);
    return unit;
  };
  for (const p of paths) {
    if (isPage(p)) { const u = unitAt(p); if (u.text === "" || !u.md) { u.text = clean(texts[p]); u.md = /\.md$/i.test(p); } } else if (isData(p)) { const u = unitAt(p); if (/_all\.csv$/i.test(p)) u.all = clean(texts[p]); else u.data = clean(texts[p]); } else if (baseOf(p) !== "index.html") st.files[p] = files[p];
  }
  if (!units.length) return { error: `the file is not a Notion export (${FORMAT})` };

  for (const u of units) {
    if (u.data !== "" || u.all !== "") {
      // the view that was exported says which columns to show; the other file has every row
      const all = readCsv(u.all || u.data);
      const head = all.length ? all[0] : [];
      const view = u.data !== "" && u.all !== "" ? readCsv(u.data)[0] || [] : head;
      const columns = view.map((name) => head.indexOf(name)).filter((at, i, list) => at >= 0 && list.indexOf(at) === i);
      u.db = { head, rows: all.slice(1), columns: columns.length ? columns : head.map((x, i) => i) };
    }
    if (u.text === "") continue;
    if (u.md) {
      const m = /^\s*#(?:[ \t]+([^\n]*))?(?:\n|$)/.exec(u.text);
      if (m) { u.title = clip((m[1] ?? "").replace(/\\([!-/:-@[-`{-~])/g, "$1")) || u.title; u.text = u.text.slice(m[0].length); }
      continue;
    }
    u.tree = parseHtml(u.text);
    const title = find(u.tree, (k) => has(k, "page-title"));
    if (title) u.title = wordsOf(title, st) || u.title;
  }

  // a folder every page is in says nothing about them
  let skip = 0;
  const parts = units.map((u) => (u.dir === "" ? [] : u.dir.split("/")));
  while (parts.every((x) => x.length > skip && x[skip] === parts[0][skip]) && !st.byPath[parts[0].slice(0, skip + 1).join("/")] && !units.some((u) => u.dir === parts[0].slice(0, skip).join("/"))) skip++;
  const holders = lookup();
  const holderOf = (dir) => {
    if (dir === "" || dir.split("/").length <= skip) return null;
    if (holders[dir] !== undefined) return holders[dir];
    const up = dirOf(dir);
    const { title, id } = nameOf(baseOf(dir));
    const near = units.filter((u) => u.dir === up);
    let unit = st.byPath[dir] || (id !== "" && near.find((u) => u.id === id)) || (id === "" && near.find((u) => u.title === clip(title) || nameOf(baseOf(u.base)).title === title)) || null;
    // a folder with no page of its own (a teamspace, "Private & Shared") becomes one that lists what is in it
    if (!unit) { unit = unitAt(`${dir}.folder`); unit.folder = true; unit.parent = holderOf(up); }
    holders[dir] = unit;
    return unit;
  };
  for (const u of units.slice()) if (!u.folder) u.parent = holderOf(u.dir);
  // exported without folders for subpages: a page is under the first one that has it as a block, a row under its database
  if (units.every((u) => !u.parent)) {
    for (const u of units) if (u.db) for (const r of u.db.rows) { const kid = units.find((x) => !x.parent && !x.db && x !== u && x.title === clip(r[0] ?? "") && x.title !== "" && isRow(x, u)); if (kid) kid.parent = u; }
    // from the pages nothing leads to, then, where two lead to each other, from the one that holds more
    const held = new Map();
    const into = new Map();
    for (const u of units) held.set(u, blockLinks(u).map((value) => targetOf(value, u.dir, st)).filter((t) => t && t.unit && t.unit !== u && !t.unit.parent).map((t) => t.unit));
    for (const list of held.values()) for (const kid of list) into.set(kid, true);
    const starts = units.filter((u) => !u.parent).sort((a, b) => (into.has(a) ? 1 : 0) - (into.has(b) ? 1 : 0) || held.get(b).length - held.get(a).length || byBytes(a.base, b.base));
    const seen = new Set();
    for (const start of starts) {
      if (seen.has(start)) continue;
      seen.add(start);
      for (const queue = [start]; queue.length;) { const u = queue.shift(); for (const kid of [...held.get(u), ...units.filter((x) => x.parent === u && !seen.has(x))]) { if (seen.has(kid)) continue; seen.add(kid); if (!kid.parent) kid.parent = u; queue.push(kid); } }
    }
  }

  // order: as a page names the ones under it, or as the rows stand; then as the export's own index has them; then by
  // name, the pages at the top that hold others first
  const index = lookup();
  let n = 0;
  for (const p of paths) if (baseOf(p) === "index.html") for (const m of texts[p].matchAll(/id="id::([0-9a-f-]{36})"/g)) { const id = m[1].split("-").join(""); if (index[id] === undefined) index[id] = n++; }
  for (const u of units) {
    if (u.parent) u.parent.kids.push(u);
    let i = 0;
    const rank = (x) => { if (x && u.rank[x.base] === undefined) u.rank[x.base] = i++; };
    for (const value of allLinks(u)) { const t = targetOf(value, u.dir, st); if (t) rank(t.unit); }
  }
  for (const u of units) if (u.db) { const titles = lookup(); let i = 0; for (const r of u.db.rows) { const t = clip(r[0] ?? ""); (titles[t] || (titles[t] = [])).push(i++); } for (const k of u.kids) if (titles[k.title] && titles[k.title].length) u.rank[k.base] = titles[k.title].shift(); }
  const far = 1e9;
  const sorted = (list, up) => list.map((u) => ({ u, a: up && up.rank[u.base] !== undefined ? up.rank[u.base] : far, b: index[u.id] !== undefined ? index[u.id] : far, k: !up && !u.kids.length ? 1 : 0, c: sortKey(u.title) })).sort((x, y) => x.a - y.a || x.b - y.b || x.k - y.k || byBytes(x.c, y.c) || byBytes(x.u.base, y.u.base)).map((x) => x.u);
  for (const u of units) u.kids = sorted(u.kids, u);
  let roots = sorted(units.filter((u) => !u.parent), null);

  // a database with no pages under it stands in the page that shows it, and one with nothing in it is left out
  for (const u of units) {
    if (!u.db || u.text !== "" || u.kids.length) continue;
    const shows = (x) => x !== u && x.text !== "" && !x.shownOn && ((u.id !== "" && x.text.includes(`id="${dashed(u.id)}"`)) || allLinks(x).some((value) => { const t = targetOf(value, x.dir, st); return t && t.unit === u; }));
    const at = (u.parent && shows(u.parent) ? u.parent : null) || units.find(shows) || null;
    if (at) { u.shownOn = at; if (u.id !== "" && at.text.includes(`id="${dashed(u.id)}"`)) u.shown = true; at.tables = [...(at.tables || []), u]; } else if (!u.db.rows.length) u.empty = true;
  }
  const keep = (list) => list.filter((u) => !u.shownOn && !u.empty);
  for (const u of units) u.kids = keep(u.kids);
  roots = keep(roots);
  if (!roots.length) return { error: "the export has no pages to import" };
  // one page that holds all the others is the front page, and the ones under it are the site's own
  let title = roots.length === 1 ? roots[0].title : "";
  if (roots.length === 1 && !roots[0].db && roots[0].kids.length) { const [home] = roots; roots = [home, ...home.kids]; home.led = home.kids; home.kids = []; }
  if (title === "" && skip > 0) { const own = nameOf(parts[0][skip - 1]).title; if (!/^export-[0-9a-f-]{8,}/i.test(own)) title = own; }
  return { roots, title };
};
/** Every address a page links to, as written. */
const allLinks = (u) => {
  if (u.links) return u.links;
  u.links = [];
  if (u.text !== "") for (const m of u.text.matchAll(u.md ? /\]\((\S+?\.(?:md|csv|html))\)/gi : /\shref="([^"<>]*)"/gi)) u.links.push(u.md ? m[1] : decode(m[1]));
  return u.links;
};
/** The ones that are a block of their own. */
const blockLinks = (u) => {
  if (!u.md) return [...u.text.matchAll(/class="link-to-page"[^<>]*>\s*<a\s[^<>]*?href="([^"<>]*)"/gi)].map((m) => decode(m[1]));
  return u.text.split("\n").map((line) => /^\[.*\]\((\S+\.(?:md|csv|html))\)$/is.exec(line.trim())).filter((m) => m).map((m) => m[1]);
};
/** Whether a page starts with properties of a database: a row of it. */
const isRow = (u, data) => (u.md ? propertyLines(u, data).rows.length > 0 : u.tree !== null && find(u.tree, (k) => has(k, "properties")) !== null) || data.db.head.length < 2;
/** The "Name: value" lines a database's row starts with, and the text after them. */
const propertyLines = (u, data) => {
  const lines = u.text.replace(/^\s*\n/, "").split("\n");
  const names = data && data.db ? data.db.head.slice(1) : [];
  const rows = [];
  let i = 0;
  for (; i < lines.length && lines[i].trim() !== ""; i++) {
    const at = lines[i].indexOf(": ");
    const name = (at < 0 ? lines[i].replace(/:$/, "") : lines[i].slice(0, at)).trim();
    if (names.includes(name) && !rows.some((r) => r.name === name)) rows.push({ name, value: at < 0 ? "" : lines[i].slice(at + 2).trim() }); else if (rows.length) rows[rows.length - 1].value += `\n${lines[i].trim()}`; else return { rows: [], rest: u.text };
  }
  return { rows, rest: lines.slice(i).join("\n") };
};

/** What a page says: its properties, then its text; a database its table; a folder what is in it. */
const pageContent = async (ctx, u, st) => {
  const parts = [];
  if (u.md) {
    const { rows, rest } = propertyLines(u, u.parent);
    parts.push(propertiesHtml(rows.map((r) => ({ name: r.name, type: "", value: r.value, html: valueHtml(r.value, u, st) })), u));
    const root = parseHtml(await markdown(ctx, readyMarkdown(rest, st)));
    // a picture's caption is written as its alternative text and again as the paragraph under it
    for (let i = 0; i < root.k.length; i++) {
      const image = root.k[i].n === "p" && root.k[i].k.length === 1 && root.k[i].k[0].n === "img" ? root.k[i].k[0] : null;
      const alt = image ? attr(image.a, "alt").trim() : "";
      let j = i + 1;
      while (j < root.k.length && root.k[j].n === "" && root.k[j].t.trim() === "") j++;
      if (alt === "" || !root.k[j] || root.k[j].n !== "p" || wordsOf(root.k[j], st) !== clip(alt.replace(MATH, (m, n) => st.math[Number(n)] ?? ""))) continue;
      const figure = newNode("figure", "");
      const caption = newNode("figcaption", "");
      caption.k = root.k[j].k;
      figure.k = [image, caption];
      root.k.splice(i, j - i + 1, figure);
    }
    parts.push(contentHtml(root, u, st));
  } else if (u.tree) {
    const root = find(u.tree, (k) => k.n === "article") || find(u.tree, (k) => k.n === "body") || u.tree;
    const header = root.k.find((k) => k.n === "header") || null;
    if (header) {
      const cover = find(header, (k) => k.n === "img" && has(k, "page-cover-image"));
      const target = cover ? targetOf(attr(cover.a, "src"), u.dir, st) : null;
      const file = target && target.file ? fileAt(target.file, st) : null;
      if (file) u.meta.image = file;
      const about = find(header, (k) => has(k, "page-description"));
      if (about) { u.about = wordsOf(about, st); parts.push(...flow([about], true, u, st)); }
      const table = find(header, (k) => has(k, "properties"));
      parts.push(propertiesHtml((table ? findAll(table, (k) => k.n === "tr") : []).map((tr) => {
        const [name, value] = ["th", "td"].map((x) => tr.k.find((k) => k.n === x) || newNode(x, ""));
        const type = (/ property-row-([a-z_]+) /.exec(tr.c) || ["", ""])[1];
        const time = find(value, (k) => k.n === "time");
        const chips = findAll(value, (k) => has(k, "selected-value"));
        const said = time && attr(time.a, "datetime") !== "" ? attr(time.a, "datetime") : chips.length ? chips.map((k) => wordsOf(k, st)).join(",") : wordsOf(value, st);
        const hidden = ["created_by", "last_edited_by"].includes(type);
        return { name: wordsOf(name, st), type, value: said, html: hidden ? "" : cellHtml(value, u, st).trim() };
      }), u));
    }
    const body = { ...root, k: root.k.filter((k) => k !== header) };
    parts.push(contentHtml(body, u, st));
  }
  if (u.db && !(u.tree && find(u.tree, (k) => k.n === "table" && has(k, "collection-content")))) parts.push(databaseTable(u, u, st));
  for (const table of u.tables || []) if (!table.shown) { table.shown = true; parts.push(table.title === "" ? "" : `<p><strong>${escText(table.title)}</strong></p>`, databaseTable(table, u, st)); }
  if (u.folder) { const li = u.kids.map((k) => { const href = unitHref(k); return href ? `<li><a href="${escAttr(href)}">${escText(k.title || "Untitled")}</a></li>` : ""; }).join(""); if (li) parts.push(`<ul>${li}</ul>`); }
  return parts.filter((x) => x !== "").join("\n");
};

/** `texts` is { path: text } of the pages and databases, `files` { path: { entry, inside? } } of everything. */
export async function convert(ctx, texts, files, name) {
  const st = { byPath: lookup(), byId: lookup(), files: lookup(), taken: lookup(), paths: lookup(), list: [], refused: lookup(), math: [], display: [], comments: 0, silent: 0, links: { pages: 0, files: 0, unresolved: 0, missingFiles: 0, notion: 0 } };
  for (const p of Object.keys(files)) if (!isNoise(p) && texts[p] === undefined) st.files[p] = files[p];
  const read = readExport(texts, files, st);
  if (read.error) return read;

  const items = [];
  const work = [];
  const used = lookup();
  let truncated = false;
  let databases = 0;
  const under = lookup();
  const add = (u, parent) => {
    if (items.length >= MAX_PAGES) { truncated = true; return; }
    const own = slugify(u.title) || (u.id !== "" ? `page-${u.id.slice(0, 8)}` : `page-${items.length + 1}`);
    const slug0 = parent ? `${parent.slug}/${own}` : own;
    let slug = slug0;
    for (let i = 2; used[slug]; i++) slug = `${slug0}-${i}`;
    used[slug] = true;
    const place = parent ? parent.id : "";
    u.item = { id: `item-${items.length + 1}`, title: u.title || "Untitled", slug, parent: parent ? parent.id : null, order: under[place] || 0, indent: parent ? parent.indent + 1 : 0, content: "<p></p>", metadata: { sourceType: "notion" } };
    bump(under, place);
    items.push(u.item);
    work.push(u);
    if (u.db) databases++;
    // past the limit what is nested deeper stands beside it instead
    for (const k of u.kids) add(k, u.item.indent < MAX_NESTING ? u.item : parent);
  };
  for (const u of read.roots) add(u, null);
  for (const u of work) {
    u.item.content = (await pageContent(ctx, u, st)) || "<p></p>";
    Object.assign(u.item.metadata, u.meta);
    if (u.item.metadata.updated !== undefined && u.item.metadata.created !== undefined && u.item.metadata.updated < u.item.metadata.created) delete u.item.metadata.updated;
    if (u.meta.tags && !u.meta.tags.length) delete u.item.metadata.tags;
  }
  const file = String(name || "").replace(/\.zip$/i, "").trim();
  const out = { title: read.title || (/^(?:export-?)?[0-9a-f]{8}-[0-9a-f-]{20,}|^$/i.test(file) ? "Imported from Notion" : file), items };
  if (st.list.length) out.files = st.list;
  if (work[0].about !== "") out.site = { description: work[0].about };
  if (truncated) out.truncated = true;
  const unused = Object.keys(st.files).filter((p) => st.taken[p] === undefined).length;
  out.stats = { pages: items.length, databases, files: st.list.length, links: st.links, refused: Object.fromEntries(Object.keys(st.refused).sort(byBytes).map((k) => [k, st.refused[k]])), unused };
  if (st.silent) out.stats.withoutAlt = st.silent;
  if (st.comments) out.stats.comments = st.comments;
  return out;
}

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

/** An import counted: { title, kinds: { pages, files }, outline, warnings? }, or the error. */
export function inspectOf(out) {
  if (!out || out.error) return out;
  const s = out.stats;
  const warnings = [];
  if (out.truncated) warnings.push(`only the first ${MAX_PAGES} pages are imported`);
  if (s.comments) warnings.push(`people's comments are left out (${s.comments})`);
  for (const [k, n] of Object.entries(s.refused)) warnings.push(`files of a type HAX does not take: .${k} (${n})`);
  if (s.links.missingFiles) warnings.push(`files the pages use are not in the export (${s.links.missingFiles})`);
  if (s.withoutAlt) warnings.push(`pictures with no description for people who can't see them: add one after the import (${s.withoutAlt})`);
  if (s.unused) warnings.push(`files no page uses are left out (${s.unused})`);
  if (s.links.unresolved) warnings.push(`links to pages that are not in the export become text (${s.links.unresolved})`);
  if (s.links.notion) warnings.push(`links that still go to Notion (${s.links.notion})`);
  const result = { title: out.title, kinds: { pages: s.pages, files: s.files }, outline: outlineOf(out.items) };
  if (warnings.length) result.warnings = warnings;
  return result;
}

const TEXT = "\\.(?:[mM][dD]|[hH][tT][mM][lL]|[cC][sS][vV])$";
/** convert and inspect: read the export, whichever way it is packed, and convert it. */
async function runImport(ctx, input) {
  const f = input && Array.isArray(input.files) && input.files.length ? input.files[0] || {} : null;
  if (!f) return { error: "a Notion export (.zip) is required" };
  const texts = lookup();
  const files = lookup();
  try {
    const options = { maxEntries: MAX_ENTRIES };
    const top = Object.keys(await ctx.archive.list(f, options)).filter((p) => !isNoise(p));
    // Notion hands people a zip with the export in it as one or more zips; unpacked and zipped again it is one
    const inner = top.some((p) => PAGE.test(p) || /\.csv$/i.test(p)) ? [] : top.filter((p) => /\.zip$/i.test(p)).sort(byBytes);
    if (inner.length > MAX_PARTS) return { error: `the file has more than ${MAX_PARTS} zips in it` };
    if (!inner.length && !top.some((p) => PAGE.test(p) || /\.csv$/i.test(p))) return { error: `the file is not a Notion export (${FORMAT})` };
    for (const inside of inner.length ? inner : [null]) {
      const source = inside === null ? f : { ...f, inside };
      const held = inside === null ? top : Object.keys(await ctx.archive.list(source, options));
      for (const p of held) if (files[p] === undefined) files[p] = inside === null ? { entry: p } : { entry: p, inside };
      const read = await ctx.archive.read(source, { ...options, match: TEXT });
      for (const p of Object.keys(read)) if (texts[p] === undefined) texts[p] = read[p];
    }
  } catch (e) { return { error: `the file could not be read: ${e.message}` }; }
  try { return await convert(ctx, texts, files, String(f.name || "")); } catch (e) { return { error: e.message }; }
}

export default {
  contracts: {
    "import.platform": {
      /**
       * Implements contract import.platform, operation convert (dispatch: chosen).
       *
       * Turns a Notion export into pages: each page of the workspace with the ones under it, in Notion's order, databases as tables that link to their rows, and callouts, toggles, columns, equations, pictures and videos as HAX elements. People's comments are left out. The files the pages use are listed for core to copy out of the zip.
       *
       * @param {object} ctx    Platform context (spec/13); archive.list and archive.read read the zip and the zips in it, contracts.call hands Markdown to core's import.file.
       * @param {object} input  { files: [{ name, data (base64) } | { name, upload, size }] } with one .zip, exported as HTML or as Markdown & CSV.
       * @returns {Promise<object>}  { title, items, files?, site?, truncated?, stats } or { error }.
       */
      async convert(ctx, input) {
        return runImport(ctx, input);
      },
      /**
       * Implements contract import.platform, operation inspect.
       *
       * Converts the export the same way convert does and counts what would come over: pages and files, the outline of titles, and what is left out, so a screen can show it before importing. No page content comes back.
       *
       * @param {object} ctx    Platform context (spec/13), as for convert.
       * @param {object} input  The same input as convert.
       * @returns {Promise<object>}  { title, kinds: { pages, files }, outline: [{ title, children? }], warnings? } or { error }.
       */
      async inspect(ctx, input) {
        return inspectOf(await runImport(ctx, input));
      },
    },
  },
};
