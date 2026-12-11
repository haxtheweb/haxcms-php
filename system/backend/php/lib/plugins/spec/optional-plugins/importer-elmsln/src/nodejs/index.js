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
    } else if (html.trim() !== "") it.content = html.trim();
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
