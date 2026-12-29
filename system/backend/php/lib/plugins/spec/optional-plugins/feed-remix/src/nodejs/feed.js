// Reading a feed (RSS 2.0, RSS 1.0, Atom). Pure: text in, plain data out. Mirrored in src/php/FeedRemixReader.php.
// Security (XML): this reads tags and text only. A document's own entities are never defined or expanded, nothing it names is
// fetched, and every step moves forward, so a hostile feed costs no more than its length.
import { createHash } from "node:crypto";

const MAX_BYTES = 5 * 1024 * 1024;
const MAX_ITEMS = 50;
const MAX_DEPTH = 60;
const MAX_NODES = 100000;
const NAMED = { amp: "&", lt: "<", gt: ">", quot: '"', apos: "'", nbsp: " ", hellip: "…", mdash: "—", ndash: "–", lsquo: "‘", rsquo: "’", ldquo: "“", rdquo: "”", laquo: "«", raquo: "»", bull: "•", middot: "·", copy: "©", reg: "®", trade: "™", deg: "°", euro: "€", pound: "£" };
const MONTHS = ["jan", "feb", "mar", "apr", "may", "jun", "jul", "aug", "sep", "oct", "nov", "dec"];
const ZONES = { est: -5, edt: -4, cst: -6, cdt: -5, mst: -7, mdt: -6, pst: -8, pdt: -7 };

const cut = (v, most) => [...v].slice(0, most).join("");
const decode = (v) => v.replace(/&(?:#(\d{1,7})|#[xX]([0-9a-fA-F]{1,6})|([a-zA-Z]{2,8}));/g, (all, dec, hex, name) => {
  if (name) return Object.hasOwn(NAMED, name) ? NAMED[name] : all;
  const n = dec ? parseInt(dec, 10) : parseInt(hex, 16);
  return n === 9 || n === 10 || n === 13 || (n >= 32 && n < 0xd800) || (n > 0xdfff && n <= 0x10ffff) ? String.fromCodePoint(n) : "";
});
// a tag's attributes may hold < and > inside quotes, so a tag is matched by skipping quoted strings
const strip = (v) => v.replace(/<(?:[^<>"']|"[^"<]*"|'[^'<]*')*>/g, " ");
/** Markup or escaped markup to plain text on one line. */
const plain = (v) => strip(decode(strip(v))).replace(/\s+/g, " ").trim();
const web = (v) => { const s = v.trim(); return /^https?:\/\/[^\s"'<>]+$/i.test(s) && s.length <= 2000 ? s : ""; };

/** The elements of a document as { name, attrs, kids, text }, names in lower case, or null when it does not end where it should. */
function tree(xml) {
  const root = { name: "", attrs: {}, kids: [], text: "" };
  const stack = [root];
  let nodes = 0;
  let i = 0;
  const top = () => stack[stack.length - 1];
  const skipTo = (mark, from) => { const at = xml.indexOf(mark, from); return at === -1 ? -1 : at + mark.length; };
  while (i < xml.length) {
    const lt = xml.indexOf("<", i);
    if (lt === -1) break;
    if (lt > i) top().text += decode(xml.slice(i, lt));
    if (xml.startsWith("<![CDATA[", lt)) {
      i = skipTo("]]>", lt + 9);
      if (i === -1) return null;
      top().text += xml.slice(lt + 9, i - 3);
    } else if (xml.startsWith("<!--", lt)) {
      i = skipTo("-->", lt + 4);
    } else if (xml.startsWith("<?", lt)) {
      i = skipTo("?>", lt + 2);
    } else if (xml.startsWith("<!", lt)) {
      // a document type: skipped whole, so an entity it defines stays an unknown name
      const end = xml.indexOf(">", lt);
      const open = xml.indexOf("[", lt);
      i = open !== -1 && open < end ? skipTo("]>", open) : skipTo(">", lt);
    } else {
      let end = lt + 1;
      let quote = "";
      for (; end < xml.length; end++) {
        const c = xml[end];
        if (quote) { if (c === quote) quote = ""; } else if (c === '"' || c === "'") quote = c; else if (c === ">") break;
      }
      if (end >= xml.length) return null;
      const inside = xml.slice(lt + 1, end);
      i = end + 1;
      const name = (/^\/?([^\s/>]+)/.exec(inside) || ["", ""])[1].toLowerCase().replace(/^atom:/, "");
      if (inside.startsWith("/")) {
        const at = stack.findLastIndex((n) => n.name === name);
        if (at > 0) stack.length = at;
      } else if (name) {
        if (++nodes > MAX_NODES || stack.length > MAX_DEPTH) return null;
        const node = { name, attrs: {}, kids: [], text: "" };
        for (const [, key, a, b] of inside.slice(0, 8000).matchAll(/\s([A-Za-z_][\w:.-]*)\s*=\s*(?:"([^"]*)"|'([^']*)')/g)) node.attrs[key.toLowerCase()] = decode(a ?? b ?? "");
        top().kids.push(node);
        if (!inside.endsWith("/")) stack.push(node);
      }
    }
    if (i === -1) return null;
  }
  return root;
}
const kids = (node, name) => (node ? node.kids.filter((k) => k.name === name) : []);
const all = (node) => node.text + node.kids.map(all).join(" ");
/** The text of the first of these elements that has any. */
const first = (node, ...names) => { for (const n of names) for (const k of kids(node, n)) { const t = all(k); if (t.trim() !== "") return t; } return ""; };

/** A feed's date (RFC 822 or ISO 8601) as an ISO date-time in UTC, or "". */
function when(value) {
  const s = value.trim();
  let m = /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,9})?)?\s?(Z|[+-]\d{2}:?\d{2})?)?$/i.exec(s);
  let p = m ? [+m[1], +m[2], +m[3], +(m[4] || 0), +(m[5] || 0), +(m[6] || 0)] : null;
  let zone = m ? m[7] || "" : "";
  if (!m) {
    m = /^(?:[a-z]{3,9},? )?(\d{1,2}) ([a-z]{3})[a-z]{0,6} (\d{4}|\d{2}) (\d{1,2}):(\d{2})(?::(\d{2}))?(?: ([a-z]{1,5}|[+-]\d{4}))?$/i.exec(s.replace(/\s+/g, " "));
    if (!m || !MONTHS.includes(m[2].toLowerCase())) return "";
    p = [+m[3] + (m[3].length === 2 ? (+m[3] < 70 ? 2000 : 1900) : 0), MONTHS.indexOf(m[2].toLowerCase()) + 1, +m[1], +m[4], +m[5], +(m[6] || 0)];
    zone = m[7] || "";
  }
  if (p[0] < 1970 || p[1] < 1 || p[1] > 12 || p[2] < 1 || p[2] > 31 || p[3] > 23 || p[4] > 59 || p[5] > 60) return "";
  const off = /^([+-])(\d{2}):?(\d{2})$/.exec(zone);
  const minutes = off ? (off[1] === "-" ? -1 : 1) * (+off[2] * 60 + +off[3]) : (ZONES[zone.toLowerCase()] || 0) * 60;
  return new Date(Date.UTC(p[0], p[1] - 1, p[2], p[3], p[4], p[5]) - minutes * 60000).toISOString();
}
/** The page an item or a feed is about: Atom's alternate link, RSS's link, or a permanent guid. */
function linkOf(node) {
  for (const l of kids(node, "link")) {
    const href = web(l.attrs.href || "");
    if (href && ["", "alternate"].includes(l.attrs.rel || "")) return href;
    if (web(l.text)) return web(l.text);
  }
  const guid = kids(node, "guid")[0];
  return guid && (guid.attrs.ispermalink || "").toLowerCase() !== "false" ? web(guid.text) : "";
}

/**
 * What a feed says.
 * @param {string} xml   the document, as text
 * @param {string} name  what to call the feed when it has no title
 * @returns {{ title, items } | { error }}  items: [{ id, title, url, description, created, source, author, tags }]
 */
export function readFeed(xml, name) {
  if (xml.length > MAX_BYTES) return { error: "The feed is too large to read" };
  const doc = tree(xml.replace(/^\uFEFF/, ""));
  if (!doc) return { error: "The feed is not complete" };
  const rss = kids(doc, "rss")[0];
  const rdf = kids(doc, "rdf:rdf")[0];
  const atom = kids(doc, "feed")[0];
  const channel = kids(rss || rdf, "channel")[0] || atom;
  if (!channel) return { error: "There is no RSS or Atom feed at this address" };
  const title = cut(plain(first(channel, "title")), 200) || name;
  const entries = atom ? kids(atom, "entry") : [...kids(channel, "item"), ...kids(rdf, "item")];
  const items = [];
  for (const e of entries.slice(0, MAX_ITEMS)) {
    const url = linkOf(e);
    const summary = plain(first(e, "description", "summary", "content:encoded", "content"));
    const said = cut(plain(first(e, "title")), 300) || cut(summary, 80);
    if (said === "") continue;
    const tags = [...kids(e, "category"), ...kids(e, "dc:subject")].map((c) => cut(plain(c.attrs.label || c.attrs.term || c.text), 80)).filter((t) => t !== "");
    const by = kids(e, "author")[0];
    items.push({
      id: createHash("sha256").update(first(e, "guid", "id").trim() || url || said).digest("hex").slice(0, 16),
      title: said,
      url,
      description: summary.length > 300 && [...summary].length > 300 ? `${cut(summary, 299)}…` : summary,
      created: when(first(e, "pubdate", "published", "dc:date", "updated")),
      source: title,
      author: cut(plain(first(e, "dc:creator") || first(by, "name") || (by ? by.text : "")), 100),
      tags: [...new Set(tags)].slice(0, 20),
    });
  }
  return { title, items };
}

/** The document as text, by the encoding it names. */
export function textOf(bytes) {
  const head = new TextDecoder("latin1").decode(bytes.slice(0, 200));
  const named = /^[^<]{0,3}<\?xml[^>]*\sencoding=["']([A-Za-z0-9_-]{1,20})["']/.exec(head);
  const label = named && /^(iso-8859-1|windows-1252|latin1)$/i.test(named[1]) ? "windows-1252" : "utf-8";
  return new TextDecoder(label).decode(bytes);
}
