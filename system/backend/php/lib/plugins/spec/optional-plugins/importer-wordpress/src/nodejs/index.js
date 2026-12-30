// WordPress export importer (Node). Mirrored in src/php/Plugin.php; both return identical results.
// Reads a WXR file (WordPress eXtended RSS, Tools > Export) as data: pages, posts, the menu's order and the addresses of
// images. The XML is read by one small scanner in both runtimes: no document type, no entities beyond XML's own and
// numbers, so nothing in a file can make it read or fetch anything else. Comments and authors are never kept.
const MAX_PAGES = 2000;
const KINDS = ["pages", "posts"];
const FILE_TYPES = /\.(jpg|jpeg|png|gif|webp|mp4|m4v|webm|mov|mp3|m4a|ogg|wav|pdf|csv|ppt|pptx|xls|xlsx|doc|docx|rtf|txt|vtt)$/i;
const IMAGE = /\.(jpg|jpeg|png|gif|webp)$/i;
// what WordPress keeps beside pages and posts, and its own bookkeeping: read for what they say, never pages themselves
const INTERNAL = ["attachment", "nav_menu_item", "wp_block", "revision", "customize_changeset", "custom_css", "oembed_cache", "user_request", "wp_template", "wp_template_part", "wp_global_styles", "wp_navigation", "wp_font_family", "wp_font_face"];
const STATUSES = ["publish", "draft", "pending", "future", "private"];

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
  return n < 9 || n > 0x10ffff || (n >= 0xd800 && n <= 0xdfff) ? m : String.fromCodePoint(n);
});
const plain = (s) => decode(untag(String(s ?? ""))).replace(/[\s\u00a0]+/g, " ").trim();
const escAttr = (v) => String(v ?? "").replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
const escText = (v) => String(v ?? "").replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
const intOf = (v) => (/^-?\d{1,15}$/.test(String(v ?? "").trim()) ? Number(String(v).trim()) : 0);
// a lookup by names out of the file, so one called "constructor" finds nothing it should not
const lookup = () => Object.create(null);
const bump = (map, key, n = 1) => { map[key] = (map[key] || 0) + n; };
const trimSlashes = (s) => { let i = 0; let n = s.length; while (i < n && s[i] === "/") i++; while (n > i && s[n - 1] === "/") n--; return s.slice(i, n); };
// percent-decoding that leaves what is not valid UTF-8 as it was
const unescapePath = (p) => { try { return decodeURIComponent(p); } catch { return p; } };
/** The last part of a page's address: as HAXCMS.cleanTitle, without outer dashes; "" when nothing is left of it. */
const slugify = (s) => String(s).toLowerCase().replace(/[^a-z0-9_]+/g, "-").replace(/^-+/, "").replace(/-+$/, "").slice(0, 80);

// ---- the export file ----

/**
 * The XML as a tree: { name, attrs (as written), text, kids }. CDATA is text, entities are decoded outside it. Elements
 * named in `skip` are counted and left out with all they hold. Resolves to { root, skipped, complete }: complete is
 * false when the file ends before its elements do (an export WordPress ran out of time writing), and what was whole by
 * then is kept.
 */
const parseXml = (xml, skip) => {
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
    if (xml.startsWith("<!", lt)) return { root: null, skipped, complete: false }; // a document type: no export has one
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
  // an item the file ends inside of is not whole: it goes
  if (!complete) for (const open of stack) if (open.name === "item") { const holder = stack[stack.indexOf(open) - 1]; holder.kids = holder.kids.filter((k) => k !== open); }
  return { root, skipped, complete };
};
const kid = (node, name) => node.kids.find((k) => k.name === name);
const said = (node, name) => { const k = kid(node, name); return k ? k.text.trim() : ""; };
const attr = (attrs, name) => { const m = new RegExp(`(?:^|\\s)${name}\\s*=\\s*(?:"([^"]*)"|'([^']*)')`, "i").exec(attrs); return m ? decode(m[1] !== undefined ? m[1] : m[2]) : ""; };

/** Seconds since 1970 of "2024-05-01 10:20:30", null for WordPress's "0000-00-00 00:00:00" and anything else. */
const parseDate = (s) => {
  const m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/.exec(String(s ?? "").trim());
  if (!m) return null;
  const [y, mo, d, h, mi, sec] = m.slice(1).map(Number);
  if (y < 1970 || mo < 1 || mo > 12 || d < 1 || d > 31 || h > 23 || mi > 59 || sec > 59) return null;
  return Date.UTC(y, mo - 1, d, h, mi, sec) / 1000;
};

/** One <item> as this importer uses it. */
const readItem = (node) => {
  const meta = lookup();
  for (const k of node.kids) if (k.name === "wp:postmeta") { const key = said(k, "wp:meta_key"); if (key[0] === "_") (meta[key] || (meta[key] = [])).push(said(k, "wp:meta_value")); }
  const terms = [];
  for (const k of node.kids) if (k.name === "category") terms.push({ domain: attr(k.attrs, "domain"), slug: attr(k.attrs, "nicename"), name: plain(k.text) });
  return {
    id: intOf(said(node, "wp:post_id")), type: said(node, "wp:post_type"), status: said(node, "wp:status"), title: plain(said(node, "title")),
    link: said(node, "link"), name: unescapePath(said(node, "wp:post_name")), parent: intOf(said(node, "wp:post_parent")), order: intOf(said(node, "wp:menu_order")),
    content: (kid(node, "content:encoded") || { text: "" }).text.replace(/\r\n?/g, "\n"), locked: said(node, "wp:post_password") !== "",
    created: parseDate(said(node, "wp:post_date_gmt")) ?? parseDate(said(node, "wp:post_date")), updated: parseDate(said(node, "wp:post_modified_gmt")) ?? parseDate(said(node, "wp:post_modified")),
    url: said(node, "wp:attachment_url"), meta, terms,
  };
};
const metaOf = (item, key) => (item.meta[key] ? item.meta[key][0] : "");

// ---- addresses ----

const URL_PARTS = /^(?:(https?):)?\/\/([^/?#]*)([^?#]*)(?:\?([^#]*))?(?:#(.*))?$/is;
/** An address in parts, { scheme, host, path, query, hash }, on `base` when it starts with one slash; else null. */
const urlParts = (value, base) => {
  const v = String(value).trim();
  const m = URL_PARTS.exec(v[0] === "/" && v[1] !== "/" ? (base ? `${base.scheme}://${base.host}${v}` : "") : v);
  if (!m || m[2] === "") return null;
  return { scheme: (m[1] || "https").toLowerCase(), host: m[2].toLowerCase(), path: m[3], query: m[4] || "", hash: m[5] || "" };
};
const bareHost = (h) => h.replace(/^www\./, "");
// one image under any of its addresses: scheme, www and query do not tell two apart
const fileKey = (u) => `${bareHost(u.host)}${unescapePath(u.path)}`;
/** Where a page of the old site was, as a path from the site's own root; null for another site. */
const sitePath = (u, base) => {
  if (!u || !base || bareHost(u.host) !== bareHost(base.host)) return null;
  const path = trimSlashes(unescapePath(u.path));
  const folder = trimSlashes(unescapePath(base.path));
  if (folder === "") return path;
  if (path === folder) return "";
  return path.startsWith(`${folder}/`) ? trimSlashes(path.slice(folder.length)) : null;
};
const queryId = (query) => { const m = /(?:^|&)(?:p|page_id|attachment_id)=(\d{1,15})(?:&|$)/.exec(query); return m ? Number(m[1]) : 0; };

/**
 * The new site's file for an address, or null when it is no file of the old site. WordPress makes several sizes of an
 * image (cat-300x200.jpg); the one its library lists is used in place of any of them.
 */
const fileFor = (value, st) => {
  let u = urlParts(value, st.base);
  if (!u) return null;
  // WordPress.com's image proxy: i0.wp.com/<host>/<path>
  const proxied = /^i\d\.wp\.com$/.test(u.host) ? /^\/([^/]+)(\/.*)$/.exec(u.path) : null;
  if (proxied) u = { ...u, host: proxied[1].toLowerCase(), path: proxied[2], query: "" };
  const m = FILE_TYPES.exec(u.path);
  if (!m) return null;
  const whole = `${u.path.slice(0, m.index).replace(/-\d{1,5}x\d{1,5}$/, "")}`;
  const known = [u.path, `${whole}${m[0]}`, `${whole}-scaled${m[0]}`].map((p) => st.library[fileKey({ host: u.host, path: p })]).find((x) => x);
  if (!known && (!st.base || bareHost(u.host) !== bareHost(st.base.host)) && !/(?:^|\.)files\.wordpress\.com$/.test(u.host)) return null;
  const url = known || `${u.scheme}://${u.host}${u.path}`;
  if (st.files[url] === undefined) {
    const at = urlParts(url, null).path;
    // uploads/2024/05/cat.jpg: the folders by year and month stay, so two images of one name stay two
    const up = at.lastIndexOf("/uploads/");
    const dated = up < 0 ? /\/(\d{4}\/\d{2}\/[^/]+)$/.exec(at) : null;
    const parts = unescapePath(up >= 0 ? at.slice(up + 9) : dated ? dated[1] : at.slice(at.lastIndexOf("/") + 1)).split("/").map((x) => x.replace(/[^A-Za-z0-9._-]+/g, "-").replace(/^[.-]+/, "")).filter((x) => x !== "");
    let path = `files/${parts.join("/")}`;
    const dot = path.lastIndexOf(".");
    for (let i = 2, p = path; st.paths[path]; i++) path = `${p.slice(0, dot)}-${i}${p.slice(dot)}`;
    st.paths[path] = true;
    st.files[url] = path;
  }
  return st.files[url];
};

/** An address that WordPress would turn into a player: YouTube or Vimeo, else null. */
const videoOf = (value) => {
  const v = String(value).trim();
  const yt = /^(?:https?:)?\/\/(?:www\.|m\.)?(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:[^#\s]*&)?v=|embed\/|shorts\/|v\/)|youtu\.be\/)([A-Za-z0-9_-]{6,20})/i.exec(v);
  if (yt) return `https://www.youtube.com/watch?v=${yt[1]}`;
  const vimeo = /^(?:https?:)?\/\/(?:www\.|player\.)?vimeo\.com\/(?:video\/)?(\d{5,12})/i.exec(v);
  return vimeo ? `https://vimeo.com/${vimeo[1]}` : null;
};
/** What WordPress embeds from an address on its own: a player for a video, a link for anything else. */
const embed = (value) => {
  const v = decode(String(value)).trim();
  const video = videoOf(v);
  if (video) return `\n\n<video-player source="${escAttr(video)}"></video-player>\n\n`;
  return /^https?:\/\//i.test(v) ? `\n\n<p><a href="${escAttr(v)}">${escText(v)}</a></p>\n\n` : "";
};

// ---- content: blocks and shortcodes to HTML ----

/**
 * The editor's block comments taken out. What a block holds is HTML already; one that holds nothing (a list of latest
 * posts, a search box) is drawn by WordPress when the page is read, so it is left out and counted. A synced pattern
 * stands for its own content, which is in the export too.
 */
const withoutBlocks = (html, st, depth) => {
  let out = "";
  let i = 0;
  while (i < html.length) {
    const at = html.indexOf("<!--", i);
    if (at < 0) { out += html.slice(i); break; }
    out += html.slice(i, at);
    const end = html.indexOf("-->", at + 4);
    if (end < 0) break;
    i = end + 3;
    const m = /^wp:([a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?)([\s\S]*)$/.exec(html.slice(at + 4, end).trim());
    if (!m || !m[2].endsWith("/")) continue;
    // a social icon is a link to a profile
    const profile = m[1] === "social-link" ? /"url"\s*:\s*"(https?:[^"\\]+)"/.exec(m[2]) : null;
    if (profile) { const service = /"service"\s*:\s*"([a-z0-9-]+)"/.exec(m[2]); out += `<li><a href="${escAttr(profile[1])}">${escText(service ? service[1] : profile[1])}</a></li>`; continue; }
    const ref = m[1] === "block" ? /"ref"\s*:\s*(\d{1,15})/.exec(m[2]) : null;
    const pattern = ref ? st.patterns[ref[1]] : undefined;
    if (pattern !== undefined && depth < 4) out += withoutBlocks(pattern, st, depth + 1);
    else bump(st.unmapped, `block:${m[1]}`);
  }
  return out;
};

const SHORTCODE = /\[(\[?)(\/?)([A-Za-z][A-Za-z0-9_-]*)((?:[\s/][^[\]]*)?)\](\]?)/g;
const KNOWN = ["caption", "wp_caption", "gallery", "embed", "video", "audio", "youtube", "vimeo", "playlist"];
// the first word of a shortcode's arguments: [youtube dQw4w9WgXcQ], [audio https://.../talk.mp3]
const firstWord = (args) => decode(args).trim().split(/\s+/)[0].replace(/^["'=]+|["']+$/g, "");
const named = (args, names) => { for (const n of names) { const v = attr(args, n); if (v !== "") return v; const bare = new RegExp(`(?:^|\\s)${n}=([^\\s"'\\]]+)`, "i").exec(args); if (bare) return decode(bare[1]); } return ""; };
/** Where code samples are, [[from, to]]: a shortcode shown in one is text. */
const codeRanges = (html, lower = html.replace(/[A-Z]/g, (c) => c.toLowerCase())) => [...html.matchAll(/<(pre|code)\b/gi)].map((m) => { const end = lower.indexOf(`</${m[1].toLowerCase()}`, m.index); return [m.index, end < 0 ? html.length : end]; });

/**
 * Shortcodes to HTML. WordPress prints a [word] it has no shortcode for, and so does this: only its own, one with
 * attributes, one that is closed, and one whose name could be no word (contact-form-7) are taken for shortcodes. One
 * with no equivalent is removed, what it wraps is kept, and it is counted.
 */
const withoutShortcodes = (html, post, st) => {
  const code = codeRanges(html);
  const tokens = [];
  let r = 0;
  for (const m of html.matchAll(SHORTCODE)) {
    while (r < code.length && code[r][1] <= m.index) r++;
    if (r < code.length && m.index >= code[r][0]) continue;
    tokens.push({ at: m.index, end: m.index + m[0].length, shown: m[1] === "[" && m[5] === "]", raw: m[0], lead: m[1], tail: m[5], close: m[2] === "/", name: m[3], key: m[3].toLowerCase(), args: m[4] });
  }
  const closers = lookup();
  tokens.forEach((t, i) => { if (t.close && !t.shown) closers[t.key] = i; });
  let out = "";
  let last = 0;
  for (let i = 0; i < tokens.length; i++) {
    const t = tokens[i];
    if (t.at < last) continue;
    out += html.slice(last, t.at);
    last = t.end;
    if (t.shown) { out += t.raw.slice(1, -1); continue; }
    if (!KNOWN.includes(t.key) && !/(?:^|\s)[A-Za-z0-9_-]+=/.test(t.args) && closers[t.key] === undefined && !/[_-]/.test(t.name)) { out += t.raw; continue; }
    // a bracket beside it is text, as in [[gallery]
    out += t.lead;
    if (t.close) { out += t.tail; continue; }
    let inner = null;
    if (closers[t.key] > i && ["caption", "wp_caption", "embed"].includes(t.key)) {
      const end = tokens.find((x, n) => n > i && x.close && !x.shown && x.key === t.key);
      inner = html.slice(t.end, end.at);
      last = end.end;
    }
    if (t.key === "caption" || t.key === "wp_caption") {
      const pic = /<a\b[^<>]*>\s*<img\b[^<>]*>\s*<\/a>|<img\b[^<>]*>/i.exec(inner || "");
      const words = named(t.args, ["caption"]) || (pic ? inner.slice(pic.index + pic[0].length).trim() : "");
      out += pic ? `\n\n<figure>${pic[0]}<figcaption>${words}</figcaption></figure>\n\n` : inner || "";
    } else if (t.key === "gallery") {
      const ids = named(t.args, ["ids", "include"]).split(",").map((x) => intOf(x)).filter((x) => x > 0);
      const pictures = ids.length ? ids.map((id) => st.attachments[id]).filter((x) => x) : st.attached[post.id] || [];
      for (const a of pictures) if (IMAGE.test(a.url)) out += `\n\n<img src="${escAttr(a.url)}" alt="${escAttr(metaOf(a, "_wp_attachment_image_alt"))}">\n\n`;
    } else if (t.key === "embed") out += embed(inner !== null ? inner : named(t.args, ["src"]));
    else if (t.key === "youtube" || t.key === "vimeo") {
      const id = named(t.args, ["id", "v", "url"]) || firstWord(t.args);
      out += embed(/^[A-Za-z0-9_-]+$/.test(id) ? (t.key === "youtube" ? `https://youtu.be/${id}` : `https://vimeo.com/${id}`) : id);
    } else if (t.key === "video" || t.key === "audio") {
      const src = named(t.args, t.key === "video" ? ["src", "mp4", "m4v", "webm", "ogv"] : ["src", "mp3", "m4a", "ogg", "wav"]) || (/^https?:\/\//i.test(firstWord(t.args)) ? firstWord(t.args) : "");
      const video = videoOf(src);
      if (src !== "") out += `\n\n<${t.key}-player source="${escAttr(video || src)}"></${t.key}-player>\n\n`;
    } else bump(st.unmapped, `shortcode:${t.key}`);
    out += t.tail;
  }
  return out + html.slice(last);
};

// wrappers that only carry a theme's layout: what they hold stands on its own
const WRAPPERS = ["div", "section", "article", "main", "header", "footer", "aside", "center", "font"];
const DROPPED = ["class", "style", "srcset", "sizes", "loading", "decoding", "fetchpriority", "align"];
/** A tag without what belongs to the old theme: classes and styles (a code sample keeps the one naming its language), data-*. */
const withoutTheme = (raw) => {
  const m = TAG_NAME.exec(raw);
  const name = m[2].toLowerCase();
  const drop = (name === "pre" || name === "code") && /\blang(?:uage)?-/i.test(attr(raw, "class")) ? DROPPED.filter((x) => x !== "class") : DROPPED;
  return raw.replace(/\s+([A-Za-z_:][A-Za-z0-9_:.-]*)(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'>]+))?/g, (a, n) => (drop.includes(n.toLowerCase()) || /^data-/i.test(n) ? "" : a));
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
 * Paragraphs for text that has none, as WordPress makes them when it shows a page: a blank line starts a new one, and a
 * single line break is kept when `breaks` is true (the classic editor). Only text outside any block, or straight in a
 * quote, is wrapped; a line that is only a video's address becomes its player.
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
        if (/^https?:\/\/[^\s<]+$/i.test(p) && videoOf(decode(p))) { out += `${embed(p).trim()}\n`; continue; }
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

/** Images become media-image, links go to the new pages, and files join the list core fetches. */
const relink = (html, st) => {
  // an image that links to its own file, or to WordPress's page about it, is the image, opened larger; media-image does
  // that itself
  html = html.replace(/<a\b[^>]*\shref=(?:"([^"]*)"|'([^']*)')[^>]*>\s*(<img\b[^>]*>)\s*<\/a>/gi, (m, a, b, img) => {
    const u = urlParts(decode(a !== undefined ? a : b), st.base);
    const path = sitePath(u, st.base);
    return u && (IMAGE.test(u.path) || path !== null && (st.imagePages[path] || st.attachments[queryId(u.query)])) ? img : m;
  });
  const image = (tag, caption) => {
    const src = attr(tag.slice(4), "src");
    if (src === "") return "";
    const file = fileFor(src, st);
    if (file) st.links.files++;
    return `<media-image source="${escAttr(file || src)}" alt="${escAttr(attr(tag.slice(4), "alt"))}"${caption ? ` caption="${escAttr(caption)}"` : ""}></media-image>`;
  };
  html = html.replace(/<figure\b[^>]*>\s*(<img\b[^>]*>)\s*(?:<figcaption\b[^>]*>([\s\S]*?)<\/figcaption>\s*)?<\/figure>/gi, (m, img, words) => image(img, plain(words)));
  html = html.replace(/<img\b[^>]*>/gi, (img) => image(img, ""));
  html = html.replace(/<iframe\b[^>]*>(?:[\s\S]*?<\/iframe>)?/gi, (tag) => { const video = videoOf(attr(tag.slice(7), "src")); return video ? `<video-player source="${escAttr(video)}"></video-player>` : tag; });
  html = html.replace(/<(audio|video)\b([^>]*)>([\s\S]*?)<\/\1\s*>/gi, (m, kind, args, inner) => {
    const from = attr(args, "src") || attr((/<source\b([^>]*)>/i.exec(inner) || ["", ""])[1], "src");
    return from === "" ? "" : `<${kind.toLowerCase()}-player source="${escAttr(from)}"></${kind.toLowerCase()}-player>`;
  });
  // a gallery is its images, one after the other, and a player needs no figure around it
  const media = "(?:<(?:media-image|video-player|audio-player)\\b[^>]*><\\/(?:media-image|video-player|audio-player)>\\s*)";
  html = html.replace(new RegExp(`<li\\b[^>]*>\\s*(${media})<\\/li>`, "gi"), "\n$1\n").replace(new RegExp(`<ul\\b[^>]*>\\s*(${media}+)<\\/ul>`, "gi"), "\n$1\n");
  html = html.replace(new RegExp(`<figure\\b[^>]*>\\s*(${media}+)(?:<figcaption\\b[^>]*>([\\s\\S]*?)<\\/figcaption>\\s*)?<\\/figure>`, "gi"), (m, all, words) => `\n\n${all.trim()}\n\n${words && plain(words) !== "" ? `<p>${words.trim()}</p>\n\n` : ""}`);
  return eachTag(html, (raw, name, closing) => {
    if (closing) return `<${raw}>`;
    const [key, media] = name === "a" ? ["href", false] : name === "video-player" || name === "audio-player" ? ["source", true] : ["", false];
    if (key === "") return `<${raw}>`;
    const value = attr(raw, key);
    const next = value === "" || value[0] === "#" ? null : media ? fileFor(value, st) : addressFor(value, st);
    if (next === null) return `<${raw}>`;
    if (media) st.links.files++;
    return `<${raw.replace(new RegExp(`(\\s${key}\\s*=\\s*)(?:"[^"]*"|'[^']*')`, "i"), () => ` ${key}="${escAttr(next)}"`)}>`;
  });
};
/** Where a link should go now: a page's slug, a file, the old site's full address, or null to leave it. */
const addressFor = (value, st) => {
  const u = urlParts(value, st.base);
  if (!u) return null;
  const path = sitePath(u, st.base);
  const id = path === null ? 0 : queryId(u.query);
  const slug = path === null ? undefined : id ? st.slugById[id] : st.slugByPath[path.toLowerCase()];
  if (slug !== undefined) { st.links.pages++; return `${slug}${u.hash ? `#${u.hash}` : ""}`; }
  const file = fileFor(value, st);
  if (file) { st.links.files++; return file; }
  if (path === null) return null;
  st.links.oldSite++;
  return value.trim()[0] === "/" && value.trim()[1] !== "/" ? `${st.base.scheme}://${st.base.host}${value.trim()}` : null;
};

/** A page's or post's content for the new site. */
const render = (post, st) => {
  const blocks = post.content.includes("<!-- wp:");
  let html = withoutBlocks(post.content, st, 0);
  html = html.replace(/<figure\b[^<>]*\bwp-block-embed\b[^<>]*>\s*<div\b[^<>]*>\s*(https?:\/\/[^\s<]+)\s*<\/div>\s*(?:<figcaption\b[^<>]*>([\s\S]*?)<\/figcaption>\s*)?<\/figure>/gi, (m, url, words) => `${embed(url)}${words && plain(words) !== "" ? `<p>${words}</p>\n\n` : ""}`);
  // a file block's second link says "Download" for the same file
  html = html.replace(/<a\b[^<>]*\bwp-block-file__button\b[^<>]*>[^<]*<\/a>/gi, "");
  html = withoutShortcodes(html, post, st);
  html = cleanHtml(html, ["script", "style", "noscript", "template"], ["html", "head", "body", "meta", "title", "link", "base"], true);
  html = eachTag(html, (raw, name, closing) => (WRAPPERS.includes(name) ? "\n\n" : closing ? `<${raw}>` : `<${withoutTheme(raw)}>`));
  html = paragraphs(relink(html, st), !blocks);
  // an image on a line of its own needs no paragraph around it
  html = html.replace(/<p>\s*((?:<media-image\b[^>]*><\/media-image>\s*)+)<\/p>/g, "$1");
  html = html.replace(/<p>(?:\s|&nbsp;)*<\/p>\n?/g, "").trim();
  return html === "" ? "<p></p>" : html;
};

// ---- the new site ----

const byText = (a, b) => (a < b ? -1 : a > b ? 1 : 0);

/** The export's channels as one: { site, items, skipped, complete }, or { error }. */
const readExports = (texts) => {
  let site = null;
  const items = [];
  const seen = lookup();
  const skipped = lookup();
  let complete = true;
  for (const xml of texts) {
    if (!xml.includes("<wp:wxr_version>")) continue;
    const tree = parseXml(xml, ["wp:comment", "wp:author"]);
    const channel = tree.root ? kid(kid(tree.root, "rss") || tree.root, "channel") : undefined;
    if (!channel) continue;
    if (!tree.complete) complete = false;
    if (tree.skipped["wp:comment"]) bump(skipped, "comments", tree.skipped["wp:comment"]);
    if (!site) site = { title: plain(said(channel, "title")), description: plain(said(channel, "description")), url: said(channel, "wp:base_blog_url") || said(channel, "link") };
    for (const k of channel.kids) {
      if (k.name !== "item") continue;
      const item = readItem(k);
      // a large export comes in parts, and a menu or an image can be in several
      if (item.id && seen[item.id]) continue;
      if (item.id) seen[item.id] = true;
      items.push(item);
    }
  }
  return site ? { site, items, skipped, complete } : { error: "the file is not a WordPress export (Tools > Export in WordPress makes one)" };
};

/** The order a menu gives pages: { page id: place }, from the menu that names the most pages. */
const menuOrder = (items, pages) => {
  const menus = lookup();
  for (const it of items) {
    if (it.type !== "nav_menu_item" || it.status !== "publish" || metaOf(it, "_menu_item_object") !== "page") continue;
    const id = intOf(metaOf(it, "_menu_item_object_id"));
    if (!pages[id]) continue;
    const menu = it.terms.find((t) => t.domain === "nav_menu");
    const key = menu ? menu.slug : "";
    (menus[key] || (menus[key] = [])).push({ id, order: it.order });
  }
  let best = [];
  for (const key of Object.keys(menus).sort(byText)) if (menus[key].length > best.length) best = menus[key];
  const place = lookup();
  best.sort((a, b) => a.order - b.order || a.id - b.id).forEach((x, i) => { if (place[x.id] === undefined) place[x.id] = i; });
  return place;
};

export function convert(texts, name, include) {
  const read = readExports(texts);
  if (read.error) return read;
  const { site, items: all, skipped } = read;
  const want = (kind) => !include.length || include.includes(kind);
  const base = urlParts(site.url, null);
  const st = { base, library: lookup(), attachments: lookup(), imagePages: lookup(), attached: lookup(), patterns: lookup(), files: lookup(), paths: lookup(), slugById: lookup(), slugByPath: lookup(), unmapped: lookup(), links: { pages: 0, files: 0, oldSite: 0 } };
  const found = { pages: [], posts: [] };
  for (const it of all) {
    if (it.type === "attachment") {
      const u = urlParts(it.url, base);
      if (!u) continue;
      st.library[fileKey(u)] = it.url;
      st.attachments[it.id] = it;
      const page = sitePath(urlParts(it.link, base), base);
      if (page && IMAGE.test(it.url)) st.imagePages[page] = true;
      if (it.parent) (st.attached[it.parent] || (st.attached[it.parent] = [])).push(it);
    } else if (it.type === "wp_block") st.patterns[it.id] = it.content;
    else if (it.type === "page" || it.type === "post") { if (STATUSES.includes(it.status)) found[`${it.type}s`].push(it); } else if (!INTERNAL.includes(it.type)) bump(skipped, it.type || "unknown");
  }
  const counts = { pages: found.pages.length, posts: found.posts.length };
  const pageById = lookup();
  if (want("pages")) for (const p of found.pages) pageById[p.id] = p;
  const place = menuOrder(all, pageById);
  // the front page's address is the site's own; it goes first
  const isFront = (p) => p.status === "publish" && p.query === "" && p.path === "";
  for (const p of [...found.pages, ...found.posts]) { const u = urlParts(p.link, base); p.path = u ? sitePath(u, base) : null; p.query = u ? u.query : ""; }
  const pageOrder = (a, b) => (isFront(a) ? 0 : 1) - (isFront(b) ? 0 : 1) || (place[a.id] ?? 1e9) - (place[b.id] ?? 1e9) || a.order - b.order || byText(a.title.toLowerCase(), b.title.toLowerCase()) || a.id - b.id;
  const children = lookup();
  for (const p of Object.values(pageById)) { const up = p.parent !== p.id && pageById[p.parent] ? p.parent : 0; (children[up] || (children[up] = [])).push(p); }

  const items = [];
  const sources = [];
  const used = lookup();
  let truncated = false;
  let unpublished = 0;
  const add = (post, title, seg, parent, order) => {
    if (items.length >= MAX_PAGES) { truncated = true; return null; }
    const own = slugify(seg) || slugify(title) || (post ? `${post.type}-${post.id}` : "page");
    const slug0 = parent ? `${parent.slug}/${own}` : own;
    let slug = slug0;
    for (let i = 2; used[slug]; i++) slug = `${slug0}-${i}`;
    used[slug] = true;
    const item = { id: `item-${items.length + 1}`, title, slug, parent: parent ? parent.id : null, order, indent: parent ? parent.indent + 1 : 0, content: "<p></p>", metadata: { sourceType: "wordpress" } };
    items.push(item);
    if (!post) return item;
    sources.push({ post, item });
    item.metadata.wordpress = { id: post.id, type: post.type };
    if (post.status !== "publish" || post.locked) { item.metadata.published = false; unpublished++; }
    if (post.created !== null) item.metadata.created = post.created;
    if (post.created !== null && post.updated !== null && post.updated > post.created) item.metadata.updated = post.updated;
    const tags = [];
    for (const t of post.terms) if ((t.domain === "category" && t.slug !== "uncategorized" || t.domain === "post_tag") && t.name !== "" && !tags.includes(t.name)) tags.push(t.name);
    if (tags.length) item.metadata.tags = tags;
    st.slugById[post.id] = slug;
    if (post.path !== null && post.query === "") {
      const old = [post.path];
      // WordPress itself sent visitors on from the addresses a post had before
      for (const was of post.meta._wp_old_slug || []) if (post.path !== "" && was !== "") old.push(`${post.path.includes("/") ? post.path.slice(0, post.path.lastIndexOf("/") + 1) : ""}${unescapePath(was)}`);
      for (const p of old) if (st.slugByPath[p.toLowerCase()] === undefined) st.slugByPath[p.toLowerCase()] = slug;
      const list = [...new Set(old)].filter((p) => p !== "" && p !== slug);
      if (list.length) item.oldAddresses = list;
    }
    return item;
  };
  const seen = lookup();
  const walk = (up, parent) => {
    (children[up] || []).sort(pageOrder).forEach((p, i) => {
      if (seen[p.id]) return;
      seen[p.id] = true;
      const item = add(p, p.title || p.name || "Untitled", p.name, parent, i);
      if (item) walk(p.id, item);
    });
  };
  walk(0, null);
  // pages that name each other as parents hang from no one; they go to the top level
  for (const p of Object.values(pageById).sort(pageOrder)) {
    if (seen[p.id] || truncated) continue;
    children[-1] = [p];
    const n = items.filter((x) => x.parent === null).length;
    const at = items.length;
    walk(-1, null);
    if (items[at]) items[at].order = n;
  }
  const posts = want("posts") ? found.posts : [];
  if (posts.length) {
    // WordPress's own posts page, which has no text, is the usual holder
    const at = sources.find((s) => s.item.parent === null && ["blog", "posts", "news"].includes(s.post.name.toLowerCase()) && plain(withoutBlocks(s.post.content, { patterns: {}, unmapped: {} }, 0)) === "");
    const holder = at ? at.item : add(null, "Posts", "posts", null, items.filter((x) => x.parent === null).length);
    const first = holder ? items.filter((x) => x.parent === holder.id).length : 0;
    if (holder) posts.sort((a, b) => (b.created ?? 1e12) - (a.created ?? 1e12) || b.id - a.id).forEach((p, i) => add(p, p.title || p.name || "Untitled", p.name, holder, first + i));
  }
  if (!items.length) return { error: "the export has no pages or posts to import" };

  // content last, once every page has its slug
  for (const { post, item } of sources) {
    item.content = render(post, st);
    const cover = st.attachments[intOf(metaOf(post, "_thumbnail_id"))];
    const file = cover && IMAGE.test(cover.url) ? fileFor(cover.url, st) : null;
    if (file) item.metadata.image = file;
  }
  const files = Object.keys(st.files).map((url) => ({ path: st.files[url], url }));
  const title = site.title || String(name || "").replace(/\.(xml|zip)$/i, "").trim() || "Imported site";
  const out = { title, items };
  if (files.length) out.files = files;
  if (site.description !== "" && site.description !== "Just another WordPress site") out.site = { description: site.description };
  if (truncated) out.truncated = true;
  out.stats = { ...counts, media: files.length, unpublished, links: st.links, skipped: sorted(skipped) };
  if (Object.keys(st.unmapped).length) out.stats.unmapped = sorted(st.unmapped);
  if (!read.complete) out.stats.cutShort = true;
  if (files.length) out.stats.hosts = [...new Set(files.map((f) => urlParts(f.url, null).host))].sort(byText);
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

/** An import counted: { title, kinds: { pages, posts, files }, selectable, outline, warnings? }, or the error. */
export function inspectOf(out) {
  if (!out || out.error) return out;
  const s = out.stats;
  const kinds = {};
  for (const k of KINDS) if (s[k]) kinds[k] = s[k];
  kinds.files = s.media;
  const warnings = [];
  if (s.cutShort) warnings.push("the export file ends early, so what WordPress had not written yet is missing; export again to get all of it");
  if (out.truncated) warnings.push(`only the first ${MAX_PAGES} pages and posts are imported`);
  if (s.unpublished) warnings.push(`drafts, private, scheduled and password protected pages come in unpublished: hidden from visitors, but still in the site's files, so delete what must stay secret (${s.unpublished})`);
  if (s.media) warnings.push(`images and files are fetched from ${s.hosts.join(", ")} when the site is made; any that are gone will be missing (${s.media})`);
  for (const [k, n] of Object.entries(s.skipped)) warnings.push(`not imported: ${k} (${n})`);
  for (const [k, n] of Object.entries(s.unmapped || {})) warnings.push(`not converted: ${k} (${n})`);
  if (s.links.oldSite) warnings.push(`links that still go to the old site (${s.links.oldSite})`);
  const result = { title: out.title, kinds, selectable: KINDS.filter((k) => s[k]), outline: outlineOf(out.items) };
  if (warnings.length) result.warnings = warnings;
  return result;
}

/** convert and inspect: read the file and convert it. */
async function runImport(ctx, input) {
  const f = input && Array.isArray(input.files) && input.files.length ? input.files[0] || {} : null;
  if (!f) return { error: "a WordPress export file (.xml) is required" };
  const name = String(f.name || "");
  const asked = Array.isArray(input.include) ? input.include : [];
  const include = asked.filter((k) => KINDS.includes(k));
  if (asked.length && !include.length) return { error: `include names no kind an export has (${KINDS.join(", ")})` };
  let texts;
  try {
    if (/\.zip$/i.test(name)) {
      const read = await ctx.archive.read(f, { match: "\\.[xX][mM][lL]$" });
      texts = Object.keys(read).sort(byText).map((k) => read[k]);
    } else texts = [await ctx.upload.text(f)];
  } catch (e) { return { error: `the file could not be read: ${e.message}` }; }
  return convert(texts, name, include);
}

export default {
  contracts: {
    "import.platform": {
      /**
       * Implements contract import.platform, operation convert (dispatch: chosen).
       *
       * Turns a WordPress export file into pages: pages under their parents in the menu's order, then posts under one page, newest first, each with its dates, tags, featured image and old addresses. Drafts, private, scheduled and password protected ones come in unpublished; comments and authors are never read. Block and shortcode markup becomes HTML and HAX elements, links between pages go to the new pages, and the images and files pages use are listed for core to fetch.
       *
       * @param {object} ctx    Platform context (spec/13); upload.text reads an .xml, archive.read the ones in a .zip.
       * @param {object} input  { files: [{ name, data (base64) } | { name, upload, size }], include?: [pages, posts] } with one file.
       * @returns {Promise<object>}  { title, items, files?, site?, truncated?, stats } or { error }.
       */
      async convert(ctx, input) {
        return runImport(ctx, input);
      },
      /**
       * Implements contract import.platform, operation inspect.
       *
       * Converts the export the same way convert does and counts what would come over: pages, posts and files, the outline of titles, and what is left out or comes in unpublished, so a screen can show it before importing. No page content comes back.
       *
       * @param {object} ctx    Platform context (spec/13), as for convert.
       * @param {object} input  The same input as convert.
       * @returns {Promise<object>}  { title, kinds: { pages, posts, files }, selectable: [kinds], outline: [{ title, children? }], warnings? } or { error }.
       */
      async inspect(ctx, input) {
        return inspectOf(await runImport(ctx, input));
      },
    },
  },
};
