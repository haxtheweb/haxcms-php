// ELMS:LN importer (Node). Mirrors src/php/Plugin.php; both return identical results.
// A published ELMS:LN (or HAXcms) site is a site.json (JSON Outline Schema) beside the pages it lists. The site.json
// gives the outline; each page's HTML is read from its location; the files a page lists in metadata.files are handed
// to core by URL. Everything is read through ctx.fetch, which reaches only the host the person gave.

const MAX_PAGES = 500;

// ASCII lower case, so Node and PHP agree on every title
const lower = (s) => String(s).replace(/[A-Z]/g, (c) => c.toLowerCase());
const slugify = (s) => lower(s).replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "").slice(0, 80);
const escapeAttr = (s) => String(s).replace(/&/g, "&amp;").replace(/"/g, "&quot;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
const isObject = (v) => v !== null && typeof v === "object" && !Array.isArray(v);
const text = (v) => (typeof v === "string" ? v : typeof v === "number" && Number.isFinite(v) ? String(v) : "");
const whole = (v, fallback) => (typeof v === "number" && Number.isInteger(v) ? v : typeof v === "string" && /^-?\d+$/.test(v.trim()) ? parseInt(v.trim(), 10) : fallback);

// --- table repair ---------------------------------------------------------------------------------------------------
// ELMS:LN course tables often mark every cell of a body row as a header (<th>), so the numbers in them read, and look,
// like headers. repairTables keeps the first cell of a row as its row header and makes the rest of a row's header cells
// data cells (<td>), for rows that already have a data cell; a row of header cells only is a header row and stays. In
// <thead>, a header cell marked scope="row" is a column header (scope="col"). Rows holding a nested table are left as
// they are. Scanning is plain string work (no regular expression over the page), the same in Node and PHP.

const NAME_END = " \t\n\r\f/>";

// the tag at k ("<" at lower[k]): { close, name, end } or null; end is the index after ">"
function tagAt(lower, k) {
  let i = k + 1;
  const close = lower[i] === "/";
  if (close) i++;
  let j = i;
  // a letter, then letters, digits or "-" (custom elements like lrnsys-button)
  while (j < lower.length && ((lower[j] >= "a" && lower[j] <= "z") || (j > i && ((lower[j] >= "0" && lower[j] <= "9") || lower[j] === "-")))) j++;
  if (j === i || (j < lower.length && NAME_END.indexOf(lower[j]) === -1)) return null;
  const end = lower.indexOf(">", j);
  if (end === -1) return null;
  return { close, name: lower.slice(i, j), end: end + 1 };
}

// an opening <th ...> tag with its scope attribute dropped or set
function withScope(tag, scope) {
  const l = lower(tag);
  const at = l.indexOf(" scope=");
  let out = tag;
  if (at !== -1) {
    let v = at + 7;
    let stop;
    if (tag[v] === '"' || tag[v] === "'") stop = tag.indexOf(tag[v], v + 1) + 1;
    else {
      stop = v;
      while (stop < tag.length && NAME_END.indexOf(tag[stop]) === -1) stop++;
    }
    if (stop <= 0) return tag;
    out = tag.slice(0, at) + tag.slice(stop);
  }
  if (scope === "") return out;
  return out.slice(0, 3) + ` scope="${scope}"` + out.slice(3);
}

function repairRow(row, inHead) {
  const l = lower(row);
  let hasTd = false;
  for (let k = l.indexOf("<"); k !== -1; k = l.indexOf("<", k + 1)) {
    const t = tagAt(l, k);
    if (t && !t.close && t.name === "td") { hasTd = true; break; }
  }
  if (!hasTd && !inHead) return row;
  let out = "";
  let from = 0;
  let cell = 0;
  let demoting = false;
  for (let k = l.indexOf("<"); k !== -1; k = l.indexOf("<", k + 1)) {
    const t = tagAt(l, k);
    if (!t || (t.name !== "th" && t.name !== "td")) continue;
    if (t.close) {
      if (t.name === "th" && demoting) {
        out += row.slice(from, k) + "</td>";
        from = t.end;
        demoting = false;
      }
      continue;
    }
    const tag = row.slice(k, t.end);
    if (t.name === "th" && hasTd && cell > 0) {
      out += row.slice(from, k) + "<td" + withScope(tag, "").slice(3);
      from = t.end;
      demoting = true;
    } else if (t.name === "th" && inHead && lower(tag).indexOf(' scope="row"') !== -1) {
      out += row.slice(from, k) + withScope(tag, "col");
      from = t.end;
    }
    cell++;
  }
  return out + row.slice(from);
}

/** A page's HTML with its tables' header cells repaired (see above); anything else is returned as it was. */
export function repairTables(html) {
  const src = String(html);
  const l = lower(src);
  if (l.indexOf("<table") === -1) return src;
  let out = "";
  let from = 0;
  let k = l.indexOf("<tr", 0);
  while (k !== -1) {
    const t = tagAt(l, k);
    if (!t || t.close || t.name !== "tr") { k = l.indexOf("<tr", k + 3); continue; }
    const end = l.indexOf("</tr>", t.end);
    if (end === -1) break;
    const stop = end + 5;
    const nested = l.slice(t.end, end).indexOf("<table") !== -1;
    if (!nested) {
      const inHead = l.lastIndexOf("<thead", k) > l.lastIndexOf("</thead>", k);
      out += src.slice(from, k) + repairRow(src.slice(k, stop), inHead);
      from = stop;
    }
    k = l.indexOf("<tr", nested ? t.end : stop);
  }
  return out + src.slice(from);
}

// --- file links ------------------------------------------------------------------------------------------------------
// ELMS:LN shows an attached file as <span class="file">, a PDF-icon <img class="file-icon"> (alt "PDF icon") and a
// lrnsys-button labelled with the file name. That reads as a generic button whose name is a file name, beside an image
// that says only "PDF icon". repairFileLinks makes each such span one <worksheet-download>: link from the button's
// href, file-size from the length in its type, title from the file name (extension dropped, _ and - as spaces), and
// label "File", so a reader sees what it is; people give better titles and labels in review. A span holding anything
// else is left as it was.

// an attribute's value as written in a tag (quoted or bare), or null
function attrOf(tag, name) {
  const l = lower(tag);
  let from = 0;
  for (;;) {
    const at = l.indexOf(name + "=", from);
    if (at === -1) return null;
    from = at + 1;
    if (NAME_END.indexOf(l[at - 1]) === -1) continue;
    let v = at + name.length + 1;
    if (tag[v] === '"' || tag[v] === "'") {
      const q = tag.indexOf(tag[v], v + 1);
      return q === -1 ? null : tag.slice(v + 1, q);
    }
    let stop = v;
    while (stop < tag.length && NAME_END.indexOf(tag[stop]) === -1) stop++;
    return tag.slice(v, stop);
  }
}

const quoteAttr = (s) => String(s).replace(/"/g, "&quot;");

function fileTitle(label) {
  let name = String(label).trim();
  const slash = name.lastIndexOf("/");
  if (slash !== -1) name = name.slice(slash + 1);
  const dot = name.lastIndexOf(".");
  if (dot > 0 && name.length - dot <= 6) name = name.slice(0, dot);
  let out = "";
  let space = false;
  for (const c of name) {
    const blank = c === "_" || c === "-" || c === " " || c === "\t" || c === "\n";
    if (blank) { space = out !== ""; continue; }
    if (space) { out += " "; space = false; }
    out += c;
  }
  return out;
}

function fileSize(type) {
  const l = lower(type || "");
  const at = l.indexOf("length=");
  if (at === -1) return "";
  let i = at + 7;
  let digits = "";
  while (i < l.length && l[i] >= "0" && l[i] <= "9") digits += l[i++];
  return digits.replace(/^0+/, "");
}

// the worksheet-download for one <span class="file">'s inside, or null when it is not just an icon and a button
function fileLink(inner) {
  const l = lower(inner);
  let k = 0;
  const skipBlank = () => { while (k < l.length && " \t\n\r\f".indexOf(l[k]) !== -1) k++; };
  skipBlank();
  let t = l[k] === "<" ? tagAt(l, k) : null;
  if (t && !t.close && t.name === "img") {
    const cls = attrOf(inner.slice(k, t.end), "class");
    if (cls === null || (" " + lower(cls) + " ").indexOf(" file-icon ") === -1) return null;
    k = t.end;
    skipBlank();
    t = l[k] === "<" ? tagAt(l, k) : null;
  }
  if (!t || t.close || l.slice(k + 1, k + 14) !== "lrnsys-button") return null;
  const open = inner.slice(k, t.end);
  const shut = l.indexOf("</lrnsys-button>", t.end);
  if (shut === -1 || l.slice(t.end, shut).trim() !== "") return null;
  k = shut + 16;
  skipBlank();
  if (k !== l.length) return null;
  const href = attrOf(open, "href");
  if (href === null || href.trim() === "") return null;
  const title = fileTitle(attrOf(open, "label") || href);
  const size = fileSize(attrOf(open, "type"));
  return `<worksheet-download title="${quoteAttr(title)}" label="File"` + (size ? ` file-size="${size}"` : "") + ` link="${quoteAttr(href.trim())}"></worksheet-download>`;
}

/** A page's HTML with ELMS:LN file links (icon + lrnsys-button in <span class="file">) as worksheet-download. */
export function repairFileLinks(html) {
  const src = String(html);
  const l = lower(src);
  if (l.indexOf("lrnsys-button") === -1) return src;
  let out = "";
  let from = 0;
  let k = l.indexOf("<span", 0);
  while (k !== -1) {
    const t = tagAt(l, k);
    if (t && !t.close && t.name === "span") {
      const cls = attrOf(src.slice(k, t.end), "class");
      const end = l.indexOf("</span>", t.end);
      if (cls !== null && lower(cls).trim() === "file" && end !== -1) {
        const swap = fileLink(src.slice(t.end, end));
        if (swap !== null) {
          out += src.slice(from, k) + swap;
          from = end + 7;
          k = l.indexOf("<span", from);
          continue;
        }
      }
    }
    k = l.indexOf("<span", k + 5);
  }
  return out + src.slice(from);
}

/** The site's address without site.json, a trailing slash, a query or a fragment; null when it is not http(s). */
export function siteBase(url) {
  let u = String(url || "").trim().replace(/[?#].*$/, "");
  if (!/^https?:\/\/[^/?#\s]+/i.test(u)) return null;
  u = u.replace(/\/site\.json$/i, "").replace(/\/+$/, "");
  return u;
}

/** A relative path inside the site, or null: no scheme, no "..", no empty or dot segment. */
function sitePath(p) {
  const s = String(p || "").replace(/\\/g, "/").replace(/^\/+/, "");
  if (s === "" || /^[a-z][a-z0-9+.-]*:/i.test(s)) return null;
  const parts = s.split("/");
  if (parts.some((x) => x === "" || x === "." || x === "..")) return null;
  return parts.join("/");
}

async function fetchJson(ctx, url) {
  const r = await ctx.fetch(url, { headers: { Accept: "application/json" } });
  if (!r || r.status >= 400) return null;
  try { return await r.json(); } catch { return null; }
}

async function fetchText(ctx, url) {
  try {
    const r = await ctx.fetch(url);
    if (!r || r.status >= 400) return null;
    return await r.text();
  } catch { return null; }
}

/** The site's site.json, read and checked: { base, json, siteName } or { error }. */
async function readSite(ctx, input) {
  const base = siteBase(input && input.url);
  if (base === null) return { error: "the address of an ELMS:LN or HAXcms site is required (https://...)" };
  let json = null;
  try { json = await fetchJson(ctx, `${base}/site.json`); } catch { json = null; }
  if (!isObject(json)) return { error: `no site.json could be read at ${base}/site.json` };
  if (!Array.isArray(json.items)) return { error: `${base}/site.json lists no pages (no items)` };
  const meta = isObject(json.metadata) && isObject(json.metadata.site) ? json.metadata.site : {};
  const siteName = text(meta.name) || base.split("/").pop();
  return { base, json, siteName };
}

/** The addresses a page had on the old site, the one visitors used most first, without the one it keeps: core redirects them (haxtheweb/issues/3580). */
function oldAddresses(list, slug) {
  const bare = (a) => { let i = 0; let n = a.length; while (i < n && a[i] === "/") i++; while (n > i && a[n - 1] === "/") n--; return a.slice(i, n); };
  return [...new Set(list.map(bare).filter((a) => a !== "" && a !== slug))];
}

/** The pages of the site.json, as items: ids item-N, parents mapped, slugs made safe and unique, in its own order. */
function outlineItems(json) {
  const sources = json.items.filter(isObject).slice(0, MAX_PAGES);
  const ids = new Map();
  sources.forEach((s, i) => { const id = text(s.id); if (id !== "" && !ids.has(id)) ids.set(id, `item-${i + 1}`); });
  const used = new Set();
  return sources.map((s, i) => {
    const title = text(s.title).trim() || "Page";
    const given = lower(text(s.slug)).replace(/^\/+|\/+$/g, "");
    let slug = /^[a-z0-9][a-z0-9/_-]*$/.test(given) && !given.includes("//") ? given : slugify(title) || "page";
    for (let n = 2, base = slug; used.has(slug); n++) slug = `${base}-${n}`;
    used.add(slug);
    const parentId = text(s.parent);
    const parent = parentId !== "" && ids.has(parentId) && ids.get(parentId) !== `item-${i + 1}` ? ids.get(parentId) : null;
    const metadata = { ...(isObject(s.metadata) ? s.metadata : {}) };
    // core lists a page's files again from what it brings into the new site
    delete metadata.files;
    delete metadata.sourceType;
    delete metadata.elmsln;
    metadata.sourceType = "elmsln";
    metadata.elmsln = { id: text(s.id), location: text(s.location) };
    const item = { id: `item-${i + 1}`, title, slug, parent, order: whole(s.order, i), indent: whole(s.indent, 0), content: "<p></p>", metadata };
    const description = text(s.description);
    if (description !== "") item.description = description;
    const old = oldAddresses([text(s.slug)], slug);
    if (old.length) item.oldAddresses = old;
    return item;
  });
}

/** Where a page's HTML is: its location under the site's address (a /<site name>/ prefix is dropped), or null. */
function pageUrl(base, siteName, location) {
  let loc = String(location || "");
  if (siteName !== "" && loc.startsWith(`/${siteName}/`)) loc = loc.slice(siteName.length + 2);
  const p = sitePath(loc);
  return p === null ? null : `${base}/${p}`;
}

/** The files the pages list (metadata.files[].url), each once, in page order: [{ path, url }]. */
function listedFiles(base, json) {
  const out = [];
  const seen = new Set();
  for (const s of json.items.filter(isObject).slice(0, MAX_PAGES)) {
    const files = isObject(s.metadata) && Array.isArray(s.metadata.files) ? s.metadata.files : [];
    for (const f of files) {
      const p = isObject(f) ? sitePath(text(f.url)) : null;
      if (p === null || seen.has(p)) continue;
      seen.add(p);
      out.push({ path: p, url: `${base}/${p}` });
    }
  }
  return out;
}

async function importSite(ctx, input) {
  const site = await readSite(ctx, input);
  if (site.error) return site;
  const { base, json, siteName } = site;
  const items = outlineItems(json);
  if (!items.length) return { error: `${base}/site.json lists no pages` };
  let unreachable = 0;
  for (const it of items) {
    const url = pageUrl(base, siteName, it.metadata.elmsln.location);
    const html = url === null ? null : await fetchText(ctx, url);
    if (html === null) {
      unreachable++;
      // a page that could not be read keeps a link to where it was, so nothing is lost silently
      if (url !== null) it.content = `<p>This page could not be read from <a href="${escapeAttr(url)}">${escapeAttr(url)}</a>.</p>`;
    } else if (html.trim() !== "") it.content = repairFileLinks(repairTables(html.trim()));
  }
  const files = listedFiles(base, json);
  const out = { title: text(json.title).trim() || siteName, items, files };
  const siteInfo = {};
  if (text(json.description).trim() !== "") siteInfo.description = text(json.description).trim();
  if (text(json.license).trim() !== "") siteInfo.license = text(json.license).trim();
  if (Object.keys(siteInfo).length) out.site = siteInfo;
  if (json.items.filter(isObject).length > MAX_PAGES) out.truncated = true;
  out.stats = { pages: items.length, media: files.length, unreachable };
  return out;
}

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

async function inspectSite(ctx, input) {
  const site = await readSite(ctx, input);
  if (site.error) return site;
  const { base, json, siteName } = site;
  const items = outlineItems(json);
  if (!items.length) return { error: `${base}/site.json lists no pages` };
  const result = { title: text(json.title).trim() || siteName, kinds: { pages: items.length, files: listedFiles(base, json).length }, outline: outlineOf(items) };
  if (json.items.filter(isObject).length > MAX_PAGES) result.warnings = [`only the first ${MAX_PAGES} pages are imported`];
  return result;
}

export default {
  contracts: {
    "import.platform": {
      /**
       * Implements contract import.platform, operation convert (dispatch: chosen).
       *
       * Reads a published ELMS:LN or HAXcms site from its address: the outline from its site.json (titles, slugs,
       * order, nesting and page metadata kept), each page's HTML from its location, and the files pages list handed to
       * core by URL. A page that cannot be read keeps a link to where it was and is counted in stats.unreachable.
       *
       * @param {object} ctx    Platform context (spec/13); ctx.fetch reaches only the host of input.url.
       * @param {object} input  { url } of the site (its address, or its site.json).
       * @returns {Promise<object>}  { title, items, files, site?, truncated?, stats } or { error }.
       */
      async convert(ctx, input) {
        try { return await importSite(ctx, input || {}); } catch (e) { return { error: e.message }; }
      },
      /**
       * Implements contract import.platform, operation inspect.
       *
       * Reads only the site's site.json and counts what convert would bring over (pages, the files they list), with the
       * outline of page titles; no page is fetched, so a screen can show it at once before importing.
       *
       * @param {object} ctx    Platform context (spec/13), as for convert.
       * @param {object} input  The same input as convert.
       * @returns {Promise<object>}  { title, kinds: { pages, files }, outline: [{ title, children? }], warnings? } or { error }.
       */
      async inspect(ctx, input) {
        try { return await inspectSite(ctx, input || {}); } catch (e) { return { error: e.message }; }
      },
    },
  },
};
