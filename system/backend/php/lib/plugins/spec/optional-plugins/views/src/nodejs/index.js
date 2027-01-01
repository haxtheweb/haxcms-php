// Views (Node). Mirrored in src/php/Plugin.php; both must answer the same and write identical bytes.
import { randomUUID } from "node:crypto";

const DAY = 86400000;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
// a field a plugin adds to pages is named after the plugin and the field
const NAME = /^[a-z][A-Za-z0-9]{0,79}$/;
// one of the site's own (OWN), or <plugin id>.<source>
const SOURCE = /^([a-z][a-z0-9]*(-[a-z0-9]+)*\.)?[a-z][a-z0-9]*(-[a-z0-9]+)*$/;
// what each type of field can be asked; link and image fields are only shown
const OPS = { text: ["is", "isNot", "contains", "empty"], tags: ["is", "isNot", "empty"], page: ["is", "isNot", "empty"], date: ["after", "before", "lastDays", "olderThan", "empty"], number: ["is", "more", "less", "empty"], link: [], image: ["empty"] };
// in a filter on a page or on tags: the page the view is on, or its tags
const THIS_PAGE = "@page";
const DISPLAYS = ["collection", "table", "grid", "carousel", "image-gallery", "media-playlist", "list", "content", "accordion", "tabs", "timeline", "chart", "tree", "downloads", "number"];
const MAX_LIMIT = 200;
const MAX_FILTERS = 20;
// a static copy has no server to search with, so the file of a view with a search box carries more than it shows at first
const MAX_SEARCHABLE = 500;
// a view about the page it is on is worked out for every page, from no more than these
const MAX_KEPT = 2000;
const MAX_VIEWS = 500;
// how many fields visitors can filter by, and how many values one offers or a group is counted for
const MAX_CHOICES = 4;
const MAX_VALUES = 100;
const WORDS_A_MINUTE = 225;

const bad = (status, error) => ({ status, body: { error } });
const EDITORS = ["admin", "editor"];
const isEditor = (user) => !!user && (user.roles || []).some((r) => EDITORS.includes(r));
const isObject = (v) => !!v && typeof v === "object" && !Array.isArray(v);
const text = (v) => (typeof v === "string" || typeof v === "number" ? String(v).trim() : "");
const lower = (v) => String(v).toLowerCase();
// counted and cut by character, never inside one
const size = (v) => [...v].length;
const cut = (v, most) => [...v].slice(0, most).join("");
const strip = (v) => String(v ?? "").replace(/<(?:[^>"']|"[^"]*"|'[^']*')*>/g, " ").replace(/\s+/g, " ").trim();
// unix seconds or milliseconds (both appear in site.json) to an ISO date-time, or "" when there is none
const iso = (v) => { const n = Number(v); if (v === undefined || v === null || v === "" || !Number.isFinite(n) || n <= 0) return ""; const ms = Math.floor(n < 1e12 ? n * 1000 : n); return ms < 253402300800000 ? new Date(ms).toISOString() : ""; };
const tagsOf = (record) => {
  const tags = record && record.metadata && record.metadata.tags;
  const list = Array.isArray(tags) ? tags : typeof tags === "string" ? tags.split(",") : [];
  return [...new Set(list.filter((t) => typeof t === "string" || typeof t === "number").map((t) => String(t).trim()).filter((t) => t !== ""))];
};

// ---- a view as it is kept ----
/** The view, cleaned, or a message saying what is wrong with it. Every writer and every shipped view goes through here. */
function checked(record) {
  const r = isObject(record) ? record : {};
  const title = text(r.title);
  if (title === "") return { message: "A view needs a title" };
  if (size(title) > 200) return { message: "A title is at most 200 characters" };
  const source = text(r.source);
  if (!SOURCE.test(source)) return { message: "Choose where the view reads from" };
  const filters = r.filters === undefined || r.filters === null ? [] : r.filters;
  if (!Array.isArray(filters) || filters.length > MAX_FILTERS) return { message: `A view has at most ${MAX_FILTERS} filters` };
  const kept = [];
  for (const f of filters) {
    const field = text(f && f.field);
    const op = text(f && f.op);
    const value = text(f && f.value);
    if (!NAME.test(field) || !Object.values(OPS).some((list) => list.includes(op))) return { message: "A filter names a field and how to compare it" };
    // a filter that is left empty would match nothing or everything; neither is what was meant
    if (value === "" && op !== "empty") return { message: "Give each filter a value, or remove it" };
    if (size(value) > 500) return { message: "A filter's value is at most 500 characters" };
    if (["after", "before"].includes(op) && !/^\d{4}-\d{2}-\d{2}$/.test(value)) return { message: "Write a date like 2027-01-15" };
    if (["lastDays", "olderThan"].includes(op) && !/^[1-9]\d{0,4}$/.test(value)) return { message: "Give a number of days, such as 30" };
    if (["more", "less"].includes(op) && !/^-?\d{1,15}(\.\d{1,6})?$/.test(value)) return { message: "Give a number to compare with" };
    kept.push({ field, op, value: op === "empty" ? "" : value });
  }
  const sort = text(r.sort);
  if (sort !== "" && !NAME.test(sort.replace(/^-/, ""))) return { message: "A view is sorted by one of its fields" };
  const limit = r.limit === undefined || r.limit === null || r.limit === "" ? 25 : Number(r.limit);
  if (!Number.isInteger(limit) || limit < 1 || limit > MAX_LIMIT) return { message: `A view shows 1 to ${MAX_LIMIT} records` };
  const fields = r.fields === undefined || r.fields === null ? [] : r.fields;
  if (!Array.isArray(fields) || fields.length > 50 || !fields.every((f) => typeof f === "string" && NAME.test(f))) return { message: "Fields are named by the source" };
  const display = text(r.display) || "collection";
  if (!DISPLAYS.includes(display) && !(display.includes(".") && SOURCE.test(display))) return { message: `"${cut(display, 40)}" is not a way to show a view` };
  const group = text(r.group);
  if (group !== "" && !NAME.test(group)) return { message: "Records are grouped by one of the source's fields" };
  const choices = r.visitorFilters === undefined || r.visitorFilters === null ? [] : r.visitorFilters;
  if (!Array.isArray(choices) || choices.length > MAX_CHOICES || !choices.every((f) => typeof f === "string" && NAME.test(f))) return { message: `Visitors can filter by at most ${MAX_CHOICES} of the source's fields` };
  const from = isObject(r.sourcePlugin) ? r.sourcePlugin : {};
  const view = { uuid: text(r.uuid), title, description: cut(text(r.description), 500), source, filters: kept, sort, limit, fields: [...new Set(fields)], display, search: r.search === true, ...(r.private === true ? { private: true } : {}), ...(r.download === true ? { download: true } : {}), ...(r.feed === true && r.private !== true && !isHere({ filters: kept }) ? { feed: true } : {}), ...(group !== "" ? { group } : {}), ...(choices.length ? { visitorFilters: [...new Set(choices)] } : {}), ...(r.paging === true ? { paging: true } : {}) };
  if (text(from.id) !== "") view.sourcePlugin = { id: cut(text(from.id), 80), title: cut(text(from.title), 200) || cut(text(from.id), 80) };
  return { view };
}
/** Whether what a view shows depends on the page it is on. A feed has no page, so such a view is never one. */
const isHere = (view) => view.filters.some((f) => f.value === THIS_PAGE);
/** What does not fit the source a view reads from, as a message, or "". */
function misfit(view, source) {
  const types = Object.fromEntries(source.fields.map((f) => [f.name, f.type]));
  // Security (private fields): a public view can't show, filter or sort by one, so nothing it answers hints at the value
  const kept = isHidden(view, source) ? null : source.fields.find((f) => f.private && [...view.filters.map((x) => x.field), view.sort.replace(/^-/, ""), ...view.fields, view.group, ...(view.visitorFilters || [])].includes(f.name));
  if (kept) return `"${kept.name}" is only for private views`;
  for (const f of view.filters) {
    if (!types[f.field]) return `${source.title} has no field "${f.field}"`;
    if (!OPS[types[f.field]].includes(f.op)) return `"${f.field}" can't be compared that way`;
    if (f.value === THIS_PAGE && !["page", "tags"].includes(types[f.field])) return `"${f.field}" can't be compared with the page it is on`;
  }
  const sort = view.sort.replace(/^-/, "");
  if (sort !== "" && (!types[sort] || ["tags", "page", "link", "image"].includes(types[sort]))) return `${source.title} can't be sorted by "${sort}"`;
  if (view.group && !["text", "tags", "date"].includes(types[view.group])) return `${source.title} can't be grouped by "${view.group}"`;
  const other = (view.visitorFilters || []).find((f) => !["text", "tags"].includes(types[f]));
  if (other) return `Visitors can't filter ${source.title} by "${other}"`;
  const wrong = view.fields.find((f) => !types[f]);
  return wrong ? `${source.title} has no field "${wrong}"` : "";
}

// ---- where records come from ----
const FILE_FIELDS = [
  { name: "title", title: "Name", type: "text" },
  { name: "kind", title: "Kind", type: "text" },
  { name: "size", title: "Size (KB)", type: "number" },
  { name: "created", title: "Added", type: "date" },
  { name: "folder", title: "Folder", type: "text" },
  { name: "width", title: "Width", type: "number" },
  { name: "height", title: "Height", type: "number" },
  { name: "pages", title: "Pages that use it", type: "tags" },
  { name: "image", title: "Image", type: "image" },
  { name: "url", title: "Link", type: "link" },
  { name: "page", title: "On the page", type: "page", show: false },
];
const OWN = [
  {
    id: "pages",
    title: "Pages",
    fields: [
      { name: "title", title: "Title", type: "text" },
      { name: "description", title: "Description", type: "text" },
      { name: "tags", title: "Tags", type: "tags" },
      { name: "created", title: "Created", type: "date" },
      { name: "updated", title: "Updated", type: "date" },
      { name: "image", title: "Image", type: "image" },
      { name: "slug", title: "Link", type: "link" },
      { name: "order", title: "Order in the site", type: "number", show: false },
      { name: "parent", title: "Parent page", type: "page", show: false },
      { name: "within", title: "Anywhere under", type: "page", show: false },
      { name: "page", title: "The page itself", type: "page", show: false },
      // extra: shown only where it is chosen, so a view that shows every field stays as it was
      { name: "type", title: "Page type", type: "text", extra: true },
      { name: "readTime", title: "Reading time (minutes)", type: "number", extra: true },
    ],
  },
  { id: "tags", title: "Tags", fields: [{ name: "title", title: "Tag", type: "text" }, { name: "count", title: "Count", type: "number" }] },
  { id: "files", title: "Files", fields: FILE_FIELDS },
  { id: "reports", title: "Site totals", fields: [{ name: "title", title: "Total", type: "text" }, { name: "about", title: "About", type: "text" }, { name: "count", title: "Count", type: "number" }] },
];
// what only people who can edit the site may list
OWN.push(
  { id: "all-pages", title: "All pages", private: true, fields: [...OWN[0].fields, { name: "status", title: "Status", type: "text" }] },
  { id: "all-files", title: "All files", private: true, fields: [...FILE_FIELDS, { name: "uses", title: "Places that use it", type: "number" }] },
  { id: "regions", title: "Regions", private: true, fields: [{ name: "title", title: "Title", type: "text" }, { name: "region", title: "Region", type: "text" }, { name: "visibility", title: "Shows on", type: "text" }, { name: "pageTitle", title: "Page", type: "text" }, { name: "page", title: "On the page", type: "page", show: false }] },
  { id: "templates", title: "Templates", private: true, fields: [{ name: "title", title: "Title", type: "text" }, { name: "description", title: "Description", type: "text" }, { name: "kind", title: "Kind", type: "text" }, { name: "tags", title: "Tags", type: "tags" }, { name: "designSystem", title: "Design system", type: "text" }, { name: "author", title: "Author", type: "text" }, { name: "files", title: "Files", type: "number" }] },
  { id: "views", title: "Saved views", private: true, fields: [{ name: "title", title: "Title", type: "text" }, { name: "description", title: "Description", type: "text" }, { name: "source", title: "Source", type: "text" }, { name: "display", title: "Display as", type: "text" }, { name: "access", title: "Who sees it", type: "text" }, { name: "plugin", title: "Plugin", type: "text" }, { name: "pages", title: "Pages that show it", type: "tags" }, { name: "uses", title: "Places that show it", type: "number" }, { name: "page", title: "On the page", type: "page", show: false }] },
);
/** The pages any visitor can open, or every page with its status, in the order of the site's menu. */
async function pageRecords(ctx, searching, everyone = true, wanted = [], added = []) {
  const all = await ctx.entities.list("page");
  const open = new Set((await ctx.entities.list("page", { listed: true })).map((p) => p.id));
  const byId = new Map(all.map((p) => [p.id, p]));
  const parentOf = (p) => (p.parent !== undefined && p.parent !== null && p.parent !== "" && byId.has(p.parent) ? p.parent : null);
  const under = new Map();
  all.forEach((p, at) => { const key = parentOf(p); if (!under.has(key)) under.set(key, []); under.get(key).push({ p, at, order: Number(p.order) || 0 }); });
  const out = [];
  const seen = new Set();
  const walk = (parent, within) => {
    for (const { p } of (under.get(parent) || []).sort((a, b) => a.order - b.order || a.at - b.at)) {
      if (seen.has(p.id)) continue;
      seen.add(p.id);
      if (open.has(p.id) || !everyone) {
        const m = isObject(p.metadata) ? p.metadata : {};
        const record = { id: p.id, title: text(p.title), description: strip(p.description), tags: tagsOf(p), created: iso(m.created), updated: iso(m.updated) || iso(m.created), image: text(m.image), slug: text(p.slug) || p.id, order: out.length + 1, parent: parentOf(p) || "", within, page: p.id, type: text(m.pageType) };
        // counting words reads the whole page, so only for a view that asks
        if (wanted.includes("readTime")) record.readTime = Math.ceil(wordsIn(p.content) / WORDS_A_MINUTE);
        const kept = isObject(m.plugins) ? m.plugins : {};
        for (const f of added) { const v = isObject(kept[f.plugin]) ? kept[f.plugin][f.field] : undefined; record[f.name] = f.type === "date" && typeof v === "number" ? iso(v) : typeof v === "boolean" ? String(v) : v; }
        if (!everyone) record.status = open.has(p.id) ? "published" : isOff(m.published) ? "unpublished" : "hidden";
        if (searching) record.search = strip(p.content);
        out.push(record);
      }
      walk(p.id, [...within, p.id]);
    }
  };
  walk(null, []);
  return out;
}
const wordsIn = (content) => { const said = strip(content); return said === "" ? 0 : said.split(" ").length; };
async function tagRecords(ctx) {
  const counts = new Map();
  for (const p of await ctx.entities.list("page", { listed: true })) for (const t of tagsOf(p)) counts.set(t, (counts.get(t) || 0) + 1);
  return [...counts].map(([tag, count]) => ({ id: tag, title: tag, count }));
}
// ---- files ----
const isOff = (v) => v === false || v === 0 || ["false", "0", "no", "off"].includes(lower(v));
const DOCUMENTS = /^(text\/|application\/(pdf|rtf|msword|epub\+zip|vnd\.(ms-|openxmlformats-|oasis\.)))/;
const kindOfFile = (type) => (/^(image|video|audio)\//.exec(type) || [])[1] || (DOCUMENTS.test(type) ? "document" : "other");
/** An address below files/ as it is written in a page, each part encoded the same way in both languages. */
const addressOf = (path) => path.split("/").map((x) => encodeURIComponent(x).replace(/[!'()*]/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`)).join("/");
const decoded = (v) => { try { return decodeURIComponent(v); } catch { return v; } };
/** Every file some content or metadata names: by its address, however it is encoded, or by its uuid. */
function namedIn(value, found = new Set()) {
  if (Array.isArray(value) || isObject(value)) for (const v of Object.values(value)) namedIn(v, found);
  if (typeof value !== "string") return found;
  if (UUID.test(lower(value))) found.add(lower(value));
  if (!value.includes("files/")) return found;
  const said = value.replace(/&amp;/g, "&");
  // to the first space (one of several in a srcset), and to the end of the attribute (a name with spaces in it)
  for (const pattern of [/files\/[^"'<>\\?#\s]+/g, /files\/[^"'<>\\?#\n]+/g]) {
    for (const [at] of said.matchAll(pattern)) for (const v of [at, at.replace(/[),;.\s]+$/, "")]) { found.add(v); found.add(decoded(v)); }
  }
  return found;
}
/**
 * The site's files. For everyone, only those a page they can open uses, and only those pages are named: never what is in
 * the folder. For editors, all of them, with how many pages, regions and site settings use each.
 */
async function fileRecords(ctx, everyone) {
  const files = (await ctx.entities.list("file")).filter((f) => text(f.path).startsWith("files/") && text(f.uuid) !== "");
  if (!files.length) return [];
  const pages = (await ctx.entities.list("page", everyone ? { listed: true } : {})).map((p) => ({ id: p.id, title: text(p.title) || p.id, names: namedIn([p.content, p.metadata]) }));
  const site = everyone ? {} : (await ctx.entities.get("site")) || {};
  const others = everyone ? [] : [...(await ctx.entities.list("region")).map((r) => namedIn([r.content, r.metadata])), namedIn([site.description, site.metadata])];
  const out = [];
  for (const f of files) {
    const path = text(f.path);
    const uses = (names) => names.has(path) || names.has(lower(text(f.uuid)));
    const on = pages.filter((p) => uses(p.names));
    if (everyone && !on.length) continue;
    const kind = kindOfFile(lower(text(f.mimetype)));
    const url = addressOf(path);
    const bytes = Number(f.size);
    out.push({
      id: text(f.uuid), title: text(f.name) || path.split("/").pop(), kind, size: Number.isFinite(bytes) ? Math.floor(bytes / 102.4 + 0.5) / 10 : null, created: iso(f.dateCreated),
      folder: path.split("/").slice(1, -1).join("/"), width: Number(f.width) > 0 ? Number(f.width) : null, height: Number(f.height) > 0 ? Number(f.height) : null,
      pages: [...new Set(on.map((p) => p.title))], image: kind === "image" ? url : "", url, page: on.map((p) => p.id), uses: on.length + others.filter(uses).length, path,
    });
  }
  return out.sort((a, b) => (a.path < b.path ? -1 : a.path > b.path ? 1 : 0));
}

// ---- the site as a whole ----
/** Totals over the pages any visitor can open, and what those pages use. Nothing else is counted. */
async function totalRecords(ctx) {
  const pages = await ctx.entities.list("page", { listed: true });
  const files = await fileRecords(ctx, true);
  const words = pages.reduce((sum, p) => sum + wordsIn(p.content), 0);
  const since = ctx.now() - 30 * DAY;
  const changed = pages.filter((p) => { const m = isObject(p.metadata) ? p.metadata : {}; const at = Date.parse(iso(m.updated) || iso(m.created)); return at >= since; }).length;
  const rows = [
    ["pages", "Pages", "Pages", pages.length],
    ["pages-changed", "Pages changed in the last 30 days", "Pages", changed],
    ["words", "Words", "Pages", words],
    ["read-time", "Minutes of reading", "Pages", Math.ceil(words / WORDS_A_MINUTE)],
    ["tags", "Tags", "Pages", new Set(pages.flatMap(tagsOf)).size],
    ["files", "Files", "Files", files.length],
    ...[["image", "Images"], ["video", "Videos"], ["audio", "Audio"], ["document", "Documents"], ["other", "Other files"]].map(([kind, title]) => [`files-${kind}`, title, "Files", files.filter((f) => f.kind === kind).length]),
  ];
  return rows.map(([id, title, about, count]) => ({ id, title, about, count }));
}
// ---- what else core keeps, for people who can edit the site ----
const titlesOf = async (ctx) => new Map((await ctx.entities.list("page")).map((p) => [p.id, text(p.title) || p.id]));
async function regionRecords(ctx) {
  const titles = await titlesOf(ctx);
  const where = { everywhere: "Every page", page: "One page", pageAndChildren: "A page and those under it" };
  return (await ctx.entities.list("region")).map((r) => {
    const m = isObject(r.metadata) ? r.metadata : {};
    const page = m.visibility === "everywhere" ? "" : text(m.page);
    return { id: text(r.id), title: text(r.title) || text(m.region) || text(r.id), region: text(m.region), visibility: where[text(m.visibility)] || "", pageTitle: titles.get(page) || "", page };
  });
}
async function templateRecords(ctx) {
  return (await ctx.entities.list("template")).map((r) => {
    const m = isObject(r.metadata) ? r.metadata : {};
    return { id: text(r.id), title: text(r.title) || text(r.id), description: text(m.description), kind: text(m.templateType), tags: tagsOf(r), designSystem: text(m.designSystem), author: text(m.author), files: Array.isArray(m.files) ? m.files.length : 0 };
  });
}
/** The views there are, and where each is shown. */
async function viewRecords(ctx) {
  const sources = new Map((await sourcesOf(ctx)).map((s) => [s.id, s]));
  const pages = (await ctx.entities.list("page")).map((p) => ({ id: p.id, title: text(p.title) || p.id, shows: embedded(p.content) }));
  const regions = (await ctx.entities.list("region")).map((r) => embedded(r.content));
  const out = [];
  for (const r of await allViews(ctx)) {
    const { view } = checked(r);
    if (!view) continue;
    const source = sources.get(view.source);
    const on = pages.filter((p) => p.shows.includes(view.uuid));
    out.push({ id: view.uuid, title: view.title, description: view.description, source: source ? source.title : view.source, display: view.display, access: isHidden(view, source || {}) ? "private" : "public", plugin: r.shipped ? text(r.shipped.title) : "", pages: on.map((p) => p.title), uses: on.length + regions.filter((shows) => shows.includes(view.uuid)).length, page: on.map((p) => p.id) });
  }
  const key = (v) => lower(v.title);
  return out.sort((a, b) => (key(a) < key(b) ? -1 : key(a) > key(b) ? 1 : a.id < b.id ? -1 : 1));
}

// ---- what plugins offer ----
/** glossaryTerm as part of a source's name: glossary-term. */
const kebab = (type) => type.replace(/[A-Z]/g, (c) => `-${c.toLowerCase()}`);
/** The records of an entity that says what a view can use (spec/04). A date kept as a unix time is read as one. */
async function entityRecords(ctx, { type, primaryKey, from }) {
  return (await ctx.entities.list(type)).map((r) => {
    const out = { id: text(r[primaryKey]) };
    for (const f of from) out[f.name] = f.type === "date" && typeof r[f.from] === "number" ? iso(r[f.from]) : r[f.from];
    return out;
  }).filter((r) => r.id !== "");
}
/** Every source a view can read now: the site's own, what active plugins offer (views.source), and their entities that say what a view can use. */
async function sourcesOf(ctx) {
  // the fields plugins add to pages, for both lists of pages
  const added = (await ctx.entities.viewFields("page")).filter((f) => NAME.test(f.name) && !OWN[0].fields.some((o) => o.name === f.name));
  const more = added.map((f) => ({ name: f.name, title: `${f.title} (${f.plugin.title})`, type: f.type, extra: true, ...(f.private ? { private: true } : {}) }));
  const out = OWN.map((s) => (["pages", "all-pages"].includes(s.id) ? { ...s, fields: [...s.fields, ...more], plugin: null, added: added.map((f) => ({ name: f.name, type: f.type, plugin: f.plugin.id, field: f.field })) } : { ...s, plugin: null }));
  for (const p of await ctx.plugins.list()) {
    if (p.id === "views" || !(p.implements || []).includes("views.source")) continue;
    const said = await ctx.contracts.call("views.source", "describe", {}, { plugin: p.id });
    for (const s of isObject(said) && Array.isArray(said.sources) ? said.sources : []) {
      const id = `${p.id}.${text(s && s.id)}`;
      const fields = (isObject(s) && Array.isArray(s.fields) ? s.fields : []).filter((f) => isObject(f) && NAME.test(text(f.name)) && OPS[text(f.type)] && !["id", "search"].includes(f.name)).map((f) => ({ name: f.name, title: text(f.title) || f.name, type: f.type, ...(f.show === false ? { show: false } : {}) }));
      if (SOURCE.test(id) && id.includes(".") && fields.some((f) => f.name === "title")) out.push({ id, title: text(s.title) || id, fields, ...(s.private === true ? { private: true } : {}), plugin: { id: p.id, title: text(said.title) || p.id } });
      else ctx.log.warn(`${p.id} offers a source views can't read: it needs an id and fields with a title`);
    }
  }
  for (const e of await ctx.entities.views()) {
    const id = `${e.plugin.id}.${kebab(e.type)}`;
    // a plugin that answers for its records itself knows better than their fields do
    if (e.plugin.id === "views" || out.some((s) => s.id === id)) continue;
    out.push({ id, title: e.title, fields: e.fields.map(({ from, ...f }) => f), ...(e.private ? { private: true } : {}), plugin: e.plugin, entity: { type: e.type, primaryKey: e.primaryKey, from: e.fields } });
  }
  return out;
}
async function recordsOf(ctx, source, { searching, live, wanted }) {
  if (source.id === "pages" || source.id === "all-pages") return pageRecords(ctx, searching, source.id === "pages", wanted, source.added);
  if (source.id === "reports") return totalRecords(ctx);
  if (source.id === "regions") return regionRecords(ctx);
  if (source.id === "templates") return templateRecords(ctx);
  if (source.id === "views") return viewRecords(ctx);
  if (source.id === "tags") return tagRecords(ctx);
  if (source.id === "files" || source.id === "all-files") return fileRecords(ctx, source.id === "files");
  if (source.entity) return entityRecords(ctx, source.entity);
  const said = await ctx.contracts.call("views.source", "records", { source: source.id.slice(source.plugin.id.length + 1), search: searching, live }, { plugin: source.plugin.id });
  return isObject(said) && Array.isArray(said.records) ? said.records.filter((r) => isObject(r) && text(r.id) !== "") : [];
}

// ---- displays plugins offer ----
/** Every display active plugins offer (views.display), but not those of a plugin being turned off. */
async function displaysOf(ctx, gone = "") {
  const out = [];
  for (const p of await ctx.plugins.list()) {
    if (p.id === gone || !(p.implements || []).includes("views.display")) continue;
    const said = await ctx.contracts.call("views.display", "describe", {}, { plugin: p.id });
    for (const d of isObject(said) && Array.isArray(said.displays) ? said.displays : []) {
      const id = `${p.id}.${text(d && d.id)}`;
      const needs = isObject(d) && Array.isArray(d.needs) ? d.needs : [];
      if (!isObject(d) || !SOURCE.test(id) || !/^[a-z][a-z0-9]*(-[a-z0-9]+)+$/.test(text(d.element)) || !needs.every((t) => typeof t === "string" && OPS[t])) { ctx.log.warn(`${p.id} offers a display views can't use: it needs an id and an element`); continue; }
      const attributes = Object.entries(isObject(d.attributes) ? d.attributes : {}).filter(([k, v]) => /^[a-z][a-z0-9-]*$/.test(k) && typeof v === "string").map(([name, value]) => ({ name, value }));
      out.push({ id, title: text(d.title) || id, element: d.element, attributes, needs, whole: d.whole === true, plugin: { id: p.id, title: text(said.title) || p.id } });
    }
  }
  return out;
}
/** The fields of a source a view may use: some are for private views only. */
const usableIn = (view, source) => source.fields.filter((f) => !f.private || isHidden(view, source));
/** A type of field a display can't do without and the source has none to show of, or "". */
const lacks = (display, fields) => display.needs.find((t) => !fields.some((f) => f.type === t && f.show !== false)) || "";
/** The records nearest today by a date, in the order they were. */
function nearest(records, field, now, most) {
  if (records.length <= most) return records;
  const far = (r) => { const at = Date.parse(valuesOf(r[field])[0] || ""); return Number.isFinite(at) ? Math.abs(at - now) : Infinity; };
  const kept = new Set(records.map((r, at) => ({ at, d: far(r) })).sort((a, b) => (a.d === b.d ? a.at - b.at : a.d - b.d)).slice(0, most).map((x) => x.at));
  return records.filter((_, at) => kept.has(at));
}

// ---- filter, sort, cut ----
const valuesOf = (v) => (Array.isArray(v) ? v : [v]).filter((x) => typeof x === "string" || typeof x === "number").map((x) => String(x)).filter((x) => x !== "");
/** Whether a record passes one filter. A field the record does not have passes none but isNot. */
function passes(record, filter, type, now) {
  const have = valuesOf(record[filter.field]).map(lower);
  const { op, value } = filter;
  if (op === "is" || op === "isNot") {
    const wanted = type === "number" ? null : (Array.isArray(value) ? value : type === "tags" ? value.split(",") : [value]).map((x) => lower(x.trim())).filter((x) => x !== "");
    const found = wanted ? wanted.some((w) => have.includes(w)) : have.some((h) => Number(h) === Number(value));
    return op === "is" ? found : !found;
  }
  if (op === "empty") return !have.length;
  if (!have.length) return false;
  if (op === "contains") return have.some((h) => h.includes(lower(value)));
  if (op === "after") return have[0].slice(0, 10) > value;
  if (op === "before") return have[0].slice(0, 10) < value;
  if (op === "lastDays") return Date.parse(record[filter.field]) >= now - Number(value) * DAY;
  if (op === "olderThan") return Date.parse(record[filter.field]) < now - Number(value) * DAY;
  return op === "more" ? Number(have[0]) > Number(value) : Number(have[0]) < Number(value);
}
/** Whether only people who can edit the site may see what a view shows: it says so, or what it reads is private. */
const isHidden = (view, source) => view.private === true || source.private === true;
/**
 * How many records have each value of a field: a date counts by its month, newest first, anything else by how many.
 * A record without the field counts under "", last, when `rest` is asked for.
 */
function tally(records, field, type, rest) {
  const counts = new Map();
  let none = 0;
  for (const r of records) {
    const values = [...new Set(valuesOf(r[field]).map((v) => (type === "date" ? v.slice(0, 7) : v)))];
    if (!values.length) none++;
    for (const v of values) counts.set(v, (counts.get(v) || 0) + 1);
  }
  const all = [...counts].map(([value, count]) => ({ value, count, key: lower(value) }));
  all.sort((a, b) => (type === "date" ? (a.value < b.value ? 1 : -1) : b.count - a.count || (a.key < b.key ? -1 : a.key > b.key ? 1 : a.value < b.value ? -1 : 1)));
  return [...all.slice(0, MAX_VALUES).map(({ value, count }) => ({ value, count })), ...(rest && none ? [{ value: "", count: none }] : [])];
}
/** A page as a view about it needs it, or null. Security: a page visitors can't open is as good as missing to them, or its tags would show. */
async function pageHere(ctx, id) {
  const page = id ? await ctx.entities.get("page", id) : null;
  if (!page) return null;
  return isEditor(ctx.user) || (await ctx.entities.list("page", { listed: true })).some((p) => p.id === page.id) ? page : null;
}
/** The filters with "this page" written out as the page, or as its tags. */
const boundTo = (page, filters, types) => filters.map((f) => (f.value === THIS_PAGE ? { ...f, value: types[f.field] === "tags" ? tagsOf(page) : page.id } : f));
/**
 * For a static copy, which records each page shows of a view about the page it is on: their places in `records`. A
 * page is only held against the records that name it or one of its tags, not against every one.
 */
function perPage(pages, records, filters, types, now, most) {
  const own = filters.filter((f) => f.value === THIS_PAGE);
  const by = own.find((f) => f.op === "is");
  const places = new Map();
  if (by) records.forEach((r, at) => { for (const v of new Set(valuesOf(r[by.field]).map(lower))) { if (!places.has(v)) places.set(v, []); places.get(v).push(at); } });
  const out = {};
  for (const page of pages) {
    const bound = boundTo(page, own, types);
    const near = by ? [...new Set((types[by.field] === "tags" ? tagsOf(page) : [page.id]).flatMap((v) => places.get(lower(v)) || []))].sort((a, b) => a - b) : null;
    const found = [];
    for (let i = 0; i < (near || records).length && found.length < most; i++) {
      const at = near ? near[i] : i;
      if (bound.every((f) => passes(records[at], f, types[f.field], now))) found.push(at);
    }
    if (found.length) out[page.id] = found;
  }
  return out;
}
/**
 * What a view shows: everything a page needs to draw it, and nothing a visitor may not see. `page` is the page it is
 * on, `pick` what a visitor filters by and `offset` how many they have. `still` is for a file a static copy reads.
 */
async function run(ctx, view, source, { q = "", live = true, most = 0, gone = "", page = "", pick = {}, offset = 0, still = false } = {}) {
  const words = view.search ? cut(lower(q), 200).split(/\s+/).filter(Boolean) : [];
  // Security (private fields): in a public view they are as good as missing, so a filter on one matches nothing
  const usable = usableIn(view, source);
  const types = Object.fromEntries(usable.map((f) => [f.name, f.type]));
  const wanted = [...view.fields, ...view.filters.map((f) => f.field), view.sort.replace(/^-/, "")];
  let records = await recordsOf(ctx, source, { searching: words.length > 0, live, wanted });
  const now = ctx.now();
  const here = isHere(view);
  const on = here && !still ? await pageHere(ctx, page) : null;
  if (here && !still && !on) records = [];
  const filters = on ? boundTo(on, view.filters, types) : view.filters.filter((f) => f.value !== THIS_PAGE);
  records = records.filter((r) => filters.every((f) => types[f.field] && passes(r, f, types[f.field], now)));
  // what visitors can choose from is everything the view has, whatever they chose already
  const offered = usable.filter((f) => (view.visitorFilters || []).includes(f.name));
  const choices = offered.map((f) => ({ name: f.name, title: f.title, values: here && still ? [] : tally(records, f.name, f.type, false) }));
  for (const f of offered) {
    const chosen = lower(cut(text(pick[f.name]), 500));
    if (chosen !== "") records = records.filter((r) => valuesOf(r[f.name]).some((v) => lower(v).trim() === chosen));
  }
  if (words.length) {
    const searched = usable.filter((f) => f.show !== false && ["text", "tags"].includes(f.type)).map((f) => f.name);
    records = records.filter((r) => { const hay = lower([...searched.flatMap((f) => valuesOf(r[f])), text(r.search)].join(" ")); return words.every((w) => hay.includes(w)); });
  }
  const by = view.sort.replace(/^-/, "");
  if (types[by]) {
    const down = view.sort.startsWith("-") ? -1 : 1;
    const key = (r) => { const v = valuesOf(r[by])[0]; return v === undefined ? null : types[by] === "number" ? Number(v) : lower(v); };
    // a record without the field goes last either way
    records = records.map((r) => ({ r, k: key(r) })).sort((a, b) => (a.k === null || b.k === null ? (a.k === null) - (b.k === null) : a.k < b.k ? -down : a.k > b.k ? down : 0)).map((x) => x.r);
  }
  // a plugin's display that is not there, or that this source can't feed, is a list
  const found = view.display.includes(".") ? (await displaysOf(ctx, gone)).find((d) => d.id === view.display) : null;
  const own = found && !lacks(found, usable) ? found : null;
  const chosen = (f) => f.show !== false && (view.fields.length ? view.fields.includes(f.name) : !f.extra);
  // a calendar and a tree have an order of their own
  const group = !own && view.display !== "tree" ? usable.find((f) => f.name === view.group) : null;
  // what it can't do without goes with it, chosen or not
  const needed = own ? own.needs.filter((t) => !usable.some((f) => f.type === t && chosen(f))).map((t) => usable.find((f) => f.type === t && f.show !== false).name) : [];
  // Security (fields): only what the source says it shows is sent, whatever else its records carry
  const shown = usable.filter((f) => needed.includes(f.name) || (view.display === "tree" && ["parent", "order"].includes(f.name)) || (view.display === "downloads" && ["kind", "size"].includes(f.name)) || (f.show !== false && (f.name === "title" || f.type === "link")) || chosen(f));
  // what it is grouped or filtered by goes too, marked as not to be shown when nobody chose it
  const quiet = usable.filter((f) => !shown.includes(f) && (f === group || offered.includes(f)));
  shown.push(...quiet);
  const send = (r) => {
    const out = { id: text(r.id) };
    for (const f of shown) {
      const values = valuesOf(r[f.name]);
      if (f.type === "tags") out[f.name] = values;
      else if (f.type === "number") out[f.name] = values.length ? Number(values[0]) : null;
      // Security (links): http, https or an address in the site; never javascript: or data:
      else if (["link", "image"].includes(f.type)) out[f.name] = values.length && !/^(?!https?:)[a-z][a-z0-9+.-]*:/i.test(values[0]) ? values[0] : "";
      else out[f.name] = values.join(", ");
    }
    return out;
  };
  const total = records.length;
  const whole = !!own && own.whole;
  const limit = whole ? MAX_SEARCHABLE : view.limit;
  const groups = group ? tally(records, group.name, group.type, true) : null;
  if (here && still) records = records.slice(0, MAX_KEPT);
  const pages = here && still ? perPage(await ctx.entities.list("page", { listed: true }), records, view.filters, types, now, whole || view.search || view.paging || offered.length ? MAX_SEARCHABLE : limit) : null;
  if (whole && !most && !pages) records = nearest(records, (shown.find((f) => f.type === "date") || {}).name, now, limit);
  return {
    view: { uuid: view.uuid, title: view.title, description: view.description, display: own || !view.display.includes(".") ? view.display : "list", ...(own ? { element: { tag: own.element, attributes: own.attributes } } : {}), search: view.search, limit, ...(isHidden(view, source) ? { private: true } : {}), ...(group ? { group: group.name } : {}), ...(view.paging && !whole ? { paging: true } : {}), ...(here ? { here: true } : {}) },
    fields: shown.map((f) => ({ name: f.name, title: f.title, type: f.type, ...(quiet.includes(f) ? { show: false } : {}) })),
    total,
    ...(offered.length ? { choices } : {}),
    ...(groups ? { groups } : {}),
    records: (pages ? records : records.slice(view.paging && !whole ? offset : 0, (view.paging && !whole ? offset : 0) + (most || limit))).map(send),
    ...(pages ? { pages } : {}),
  };
}

// ---- views by uuid ----
// Security (private views): a site's own files are public, and a private view's title and filters can name people, so it is
// an entity of its own kept outside the site folder
const kindOf = (view) => (view.private ? "privateView" : "view");
/** Every view there is, stored and shipped, each once: one being moved is in both places for a moment. */
async function allViews(ctx) {
  const hidden = await ctx.entities.list("privateView");
  const moved = new Set(hidden.map((v) => v.uuid));
  return [...hidden, ...(await ctx.entities.list("view")).filter((v) => !moved.has(v.uuid))];
}
/** The view with this uuid, stored or shipped, or null. A shipped one that is not valid is as good as missing. */
async function find(ctx, id) {
  const uuid = lower(text(id));
  const record = UUID.test(uuid) ? (await ctx.entities.get("privateView", uuid)) || (await ctx.entities.get("view", uuid)) : null;
  if (!record) return null;
  const { view, message } = checked(record);
  if (!view) { ctx.log.warn(`view ${uuid} is left out: ${message}`); return null; }
  return record.shipped ? { ...view, shipped: record.shipped } : view;
}
const isPrivate = async (ctx) => { const site = (await ctx.entities.get("site")) || {}; const v = site.metadata && site.metadata.site && site.metadata.site.settings && site.metadata.site.settings.private; return v === true || v === "true"; };
const answer = (r) => (r.veto ? bad(r.veto.status || 409, r.veto.message) : r.conflict ? bad(409, "Someone else changed this view; open it again") : { view: checked(r.record).view });
/** Why a view can't be shown the way it says, or "". One whose display went away keeps it, and can still be changed. */
async function misshown(ctx, view, source, before) {
  if (!view.display.includes(".")) return "";
  const display = (await displaysOf(ctx)).find((d) => d.id === view.display);
  if (!display) return view.display === before ? "" : "That display is not available; turn on the plugin that offers it";
  const type = lacks(display, usableIn(view, source));
  return type ? `${display.title} needs a field of type ${type}, and ${source.title} has none` : "";
}
/** Save what a request sent on top of what is there, once its source can answer it. */
async function save(ctx, base, body) {
  const sent = isObject(body) ? body : {};
  const next = { ...base };
  for (const k of ["title", "description", "source", "filters", "sort", "limit", "fields", "display", "search", "private", "download", "feed", "group", "visitorFilters", "paging"]) if (sent[k] !== undefined) next[k] = sent[k];
  const { view, message } = checked(next);
  if (!view) return bad(422, message);
  const source = (await sourcesOf(ctx)).find((s) => s.id === view.source);
  if (!source) return bad(422, "That source is not available; turn on the plugin that offers it");
  const wrong = misfit(view, source) || (await misshown(ctx, view, source, base.display));
  if (wrong) return bad(422, wrong);
  delete view.sourcePlugin;
  if (source.plugin) view.sourcePlugin = source.plugin;
  if (source.private) view.private = true;
  // Security (feeds): nothing private has a public address
  if (view.private) delete view.feed;
  const said = answer(await ctx.entities.save(kindOf(view), view));
  // it changed sides: the copy where it was goes, and with it the file a static copy reads
  const other = kindOf({ private: !view.private });
  const left = said.view ? await ctx.entities.get(other, view.uuid) : null;
  if (left && !left.shipped) await ctx.entities.delete(other, view.uuid);
  return said;
}
/** The uuids a page's or region's content embeds. */
const embedded = (content) => (String(content || "").includes("<site-view") ? [...String(content).matchAll(/\sview=["']?([0-9a-fA-F]{8}-[0-9a-fA-F-]{27})/g)].map((m) => lower(m[1])) : []);

// ---- feeds: a view's records at an address anyone can read, the same on a live site and in a static copy ----
/** What a feed can be read as. RSS is read away from the site, so it needs the site's own address for its links. */
const feedTypes = (ctx) => (ctx.site.hasUrl === false ? ["csv", "json"] : ["rss", "csv", "json"]);
const feedFile = (uuid, type) => `views-${uuid}.${type === "rss" ? "xml" : type}`;
// XML has no way to write control characters
const xml = (v) => String(v ?? "").replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\ufffe\uffff]/g, "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&apos;" })[c]);
/** A link as a whole address, when the site's own is known. */
const whole = (ctx, link) => (!link || /^(https?:)?\/\//i.test(link) || ctx.site.hasUrl === false ? link : ctx.site.url + link.replace(/^\/+/, ""));
/** Records as a spreadsheet, its columns named the way people see them. */
const sheet = (all, records, fields = all.filter((f) => f.show !== false)) => row(fields.map((f) => f.title)) + records.map((r) => row(fields.map((f) => r[f.name]))).join("");
/** A date for reading: the day, and the hour when there is one. */
const said = (v) => (/^\d{4}-\d{2}-\d{2}$/.test(v) || v.slice(11, 19) === "00:00:00" ? v.slice(0, 10) : `${v.slice(0, 10)} ${v.slice(11, 16)} UTC`);
function rss(ctx, view, { fields, records }) {
  const of = (type) => fields.filter((f) => f.type === type).map((f) => f.name);
  // the date it is sorted by says when something is from; else its first
  const date = of("date").find((n) => n === view.sort.replace(/^-/, "")) || of("date")[0];
  const link = of("link")[0];
  const facts = fields.filter((f) => ["text", "number", "date"].includes(f.type) && !["title", "description", date].includes(f.name));
  const items = records.map((r) => {
    const at = date ? Date.parse(r[date]) : NaN;
    // readers hold back or drop what is dated ahead, such as an event to come: its date is said in words
    const past = Number.isFinite(at) && at <= ctx.now();
    const ahead = date && !past ? fields.filter((f) => f.name === date) : [];
    const about = [r.description, ...[...ahead, ...facts].map((f) => { const v = r[f.name]; return v === null || v === undefined || v === "" ? "" : `${f.title}: ${f.type === "date" ? said(v) : v}`; })].filter(Boolean).join(" \u00b7 ");
    const to = link ? whole(ctx, r[link]) : "";
    return `    <item>\n      <title>${xml(r.title)}</title>\n${to ? `      <link>${xml(to)}</link>\n` : ""}      <description>${xml(about)}</description>\n${of("tags").flatMap((n) => r[n]).map((t) => `      <category>${xml(t)}</category>\n`).join("")}      <guid isPermaLink="false">${xml(`${view.uuid}/${r.id}`)}</guid>\n${past ? `      <pubDate>${new Date(at).toUTCString()}</pubDate>\n` : ""}    </item>\n`;
  }).join("");
  return `<?xml version="1.0" encoding="utf-8"?>\n<rss xmlns:atom="http://www.w3.org/2005/Atom" version="2.0">\n  <channel>\n    <title>${xml(view.title)}</title>\n    <link>${xml(ctx.site.url)}</link>\n    <description>${xml(view.description || view.title)}</description>\n    <generator>HAXcms</generator>\n    <atom:link href="${xml(ctx.site.url + feedFile(view.uuid, "rss"))}" rel="self" type="application/rss+xml"/>\n${items}  </channel>\n</rss>\n`;
}
// what is left at the address of a feed that is no more: still RSS, so a reader sees no error, and says nothing of what it was
const NO_RSS = `<?xml version="1.0" encoding="utf-8"?>\n<rss version="2.0">\n  <channel>\n    <title/>\n    <link/>\n    <description/>\n  </channel>\n</rss>\n`;
/** Write a view's feed from what it shows, as many records as it lists on a page. */
async function putFeed(ctx, view, results) {
  const shown = { fields: results.fields.filter((f) => f.show !== false), records: results.records.slice(0, results.view.limit) };
  const links = shown.fields.filter((f) => ["link", "image"].includes(f.type)).map((f) => f.name);
  await write(ctx, feedFile(view.uuid, "csv"), sheet(shown.fields, shown.records.map((r) => ({ ...r, ...Object.fromEntries(links.map((n) => [n, whole(ctx, r[n])])) }))));
  await write(ctx, feedFile(view.uuid, "rss"), feedTypes(ctx).includes("rss") ? rss(ctx, view, shown) : NO_RSS);
}

// ---- files a static copy reads ----
const fileOf = (uuid) => `views-${uuid}.json`;
/**
 * Write the results of every view a page or region shows or that is a feed, and empty the files of one that is neither
 * any more. `gone` is a
 * plugin being turned off: it still answers while its hooks run, and its views and sources are already left out.
 */
async function writeFiles(ctx, gone = "") {
  const kept = await ctx.storage.read("files");
  const before = Array.isArray(kept) ? kept.filter((u) => UUID.test(String(u))) : [];
  const now = [];
  const fed = [];
  // a private site's pages are not for everyone, so neither is a list of them
  if (!(await isPrivate(ctx))) {
    const places = [...(await ctx.entities.list("page")), ...(await ctx.entities.list("region"))];
    const feeds = (await ctx.entities.list("view")).filter((v) => v.feed === true).map((v) => lower(text(v.uuid)));
    const used = [...new Set([...places.flatMap((p) => embedded(p.content)), ...feeds])].sort();
    const sources = used.length ? await sourcesOf(ctx) : [];
    for (const uuid of used) {
      const view = await find(ctx, uuid);
      const source = view && sources.find((s) => s.id === view.source);
      if (!source || isHidden(view, source) || (gone !== "" && [view.shipped && view.shipped.plugin, source.plugin && source.plugin.id].includes(gone))) continue;
      const results = await run(ctx, view, source, { live: false, most: view.search || view.paging || view.visitorFilters ? MAX_SEARCHABLE : 0, gone, still: true });
      // whoever reads the data somewhere else is told what its links are relative to
      await put(ctx, uuid, view.feed && ctx.site.hasUrl !== false ? { ...results, site: ctx.site.url } : results);
      now.push(uuid);
      if (!view.feed) continue;
      await putFeed(ctx, view, results);
      fed.push(uuid);
    }
  }
  for (const uuid of before) if (!now.includes(uuid)) await put(ctx, uuid, {});
  const next = [...new Set([...now, ...before])].sort();
  if (JSON.stringify(next) !== JSON.stringify(before)) await ctx.storage.write("files", next);
  const were = await ctx.storage.read("feeds");
  const old = Array.isArray(were) ? were.filter((u) => UUID.test(String(u))) : [];
  for (const uuid of old) if (!fed.includes(uuid)) { await write(ctx, feedFile(uuid, "csv"), ""); await write(ctx, feedFile(uuid, "rss"), NO_RSS); }
  const all = [...new Set([...fed, ...old])].sort();
  if (JSON.stringify(all) !== JSON.stringify(old)) await ctx.storage.write("feeds", all);
  return now.length;
}
async function put(ctx, uuid, results) {
  await write(ctx, fileOf(uuid), `${JSON.stringify(results)}\n`);
}
async function write(ctx, file, content) {
  if ((await ctx.files.readManaged(file)) !== content) await ctx.files.writeManaged(file, content);
}
/** What a visitor filters by, from a request: { field: value } as JSON. Anything else is no choice at all. */
const picked = (v) => { try { const said = JSON.parse(cut(text(v), 4000)); return isObject(said) ? said : {}; } catch { return {}; } };
const startAt = (v) => (/^\d{1,6}$/.test(text(v)) ? Number(v) : 0);
/** One row of a spreadsheet. A cell that starts like a formula is kept from being one. */
const row = (cells) => `${cells.map((c) => { let v = Array.isArray(c) ? c.join(", ") : c === null || c === undefined ? "" : String(c); if (/^[=+\-@\t\r]/.test(v) && !/^-?\d{1,15}(\.\d{1,6})?$/.test(v)) v = `'${v}`; return /[",\r\n]/.test(v) ? `"${v.replace(/"/g, '""')}"` : v; }).join(",")}\r\n`;
/**
 * entity.after.*: the files follow a change to a view, or to a record of an entity views can use. Records saved
 * together in a bulk transaction only leave a mark, so a hundred of them write the files once, when the work is done.
 */
async function follow(ctx) {
  if (ctx.transaction.marks.viewsFiles) return;
  if (ctx.entityType !== "view" && !(await ctx.entities.views()).some((e) => e.type === ctx.entityType)) return;
  if (ctx.transaction.bulk) ctx.transaction.marks.viewsFiles = true;
  else await writeFiles(ctx);
}
/** entity.before.*: any writer's view is held to the same rules. */
const guard = (ctx) => { const { view, message } = checked(ctx.subject); return view ? { ...ctx.subject, ...view } : ctx.veto(message, 422); };

export default {
  operations: {
    /**
     * Implements operation viewsList.
     *
     * Every view the site can show, by title: its own and those active plugins ship (marked shipped), each saying whether its source is there, and the sources with their fields for the builder.
     *
     * @param {object} ctx
     * @returns {Promise<object>}  { views, sources, displays, pluginDisplays, feeds }
     */
    async viewsList(ctx) {
      const sources = await sourcesOf(ctx);
      const views = [];
      for (const r of await allViews(ctx)) {
        const { view } = checked(r);
        if (!view) continue;
        const source = sources.find((s) => s.id === view.source);
        views.push({ ...view, ...(source && isHidden(view, source) ? { private: true } : {}), ...(r.shipped ? { shipped: r.shipped } : {}), available: !!source });
      }
      const key = (v) => lower(v.title);
      views.sort((a, b) => (key(a) < key(b) ? -1 : key(a) > key(b) ? 1 : a.uuid < b.uuid ? -1 : 1));
      // how an entity's records are read is the server's business
      return { views, sources: sources.map(({ entity, added, ...s }) => s), displays: DISPLAYS, pluginDisplays: (await displaysOf(ctx)).map(({ id, title, needs, whole, plugin }) => ({ id, title, needs, whole, plugin })), feeds: feedTypes(ctx) };
    },
    /**
     * Implements operation viewsGet.
     *
     * One view, and the pages that show it, so someone about to change or delete it knows where it is used.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id
     * @returns {Promise<object>}  { view, pages: [{ id, title }] }, or a 404
     */
    async viewsGet(ctx, req) {
      const view = await find(ctx, req.params.id);
      if (!view) return bad(404, "No such view");
      const pages = (await ctx.entities.list("page")).filter((p) => embedded(p.content).includes(view.uuid)).map((p) => ({ id: p.id, title: text(p.title) || p.id }));
      return { view, pages };
    },
    /**
     * Implements operation viewsCreate.
     *
     * Saves a new view after checking it against its source.
     *
     * @param {object} ctx
     * @param {object} req  req.body: the view
     * @returns {Promise<object>}  { view }, or a 422 saying what is wrong
     */
    async viewsCreate(ctx, req) {
      if ((await allViews(ctx)).length >= MAX_VIEWS) return bad(422, `A site keeps at most ${MAX_VIEWS} views`);
      return save(ctx, { uuid: randomUUID() }, req.body);
    },
    /**
     * Implements operation viewsUpdate.
     *
     * Changes one of the site's own views; every page that shows it follows. A shipped view is refused.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.body: the fields that change
     * @returns {Promise<object>}  { view }, a 404, a 409 for a shipped view or a 422
     */
    async viewsUpdate(ctx, req) {
      const view = await find(ctx, req.params.id);
      if (!view) return bad(404, "No such view");
      if (view.shipped) return bad(409, `This view comes with ${view.shipped.title} and is read-only; make a copy to change it`);
      return save(ctx, view, req.body);
    },
    /**
     * Implements operation viewsDelete.
     *
     * Deletes one of the site's own views. Pages that show it then show visitors nothing in its place.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id
     * @returns {Promise<object>}  { deleted }, a 404 or a 409 for a shipped view
     */
    async viewsDelete(ctx, req) {
      const view = await find(ctx, req.params.id);
      if (!view) return bad(404, "No such view");
      if (view.shipped) return bad(409, `This view comes with ${view.shipped.title} and is read-only`);
      const r = await ctx.entities.delete(kindOf(view), view.uuid);
      return r && r.veto ? bad(r.veto.status || 409, r.veto.message) : { deleted: view.uuid };
    },
    /**
     * Implements operation viewsCopy.
     *
     * Saves a view's settings under a new uuid as the site's own, which is how a shipped view is changed.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.body.title: its name, else the original's with (copy)
     * @returns {Promise<object>}  { view }, or a 404
     */
    async viewsCopy(ctx, req) {
      const from = await find(ctx, req.params.id);
      if (!from) return bad(404, "No such view");
      const { shipped, ...view } = from;
      void shipped;
      return save(ctx, { ...view, uuid: randomUUID(), title: text(req.body && req.body.title) || `${cut(view.title, 190)} (copy)` }, {});
    },
    /**
     * Implements operation viewsResults.
     *
     * What a page shows for a view. Whoever asks gets what a visitor may see, so a page looks the same to its author. A private view answers only people who can edit the site, a private site only someone signed in; to anyone else both are the same 404 as a view that is not there, which names no plugin.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.query.q: words to search for, when the view has a search box; page: the page it is on; pick: what a visitor filters by, as JSON; offset: how many they have
     * @returns {Promise<object>}  { view, fields, total, records }, or a 404
     */
    async viewsResults(ctx, req) {
      const view = !ctx.user && (await isPrivate(ctx)) ? null : await find(ctx, req.params.id);
      const source = view && (await sourcesOf(ctx)).find((s) => s.id === view.source);
      if (!source || (isHidden(view, source) && !isEditor(ctx.user))) return bad(404, "Nothing to show");
      const results = await run(ctx, view, source, { q: text(req.query && req.query.q), page: text(req.query && req.query.page), pick: picked(req.query && req.query.pick), offset: startAt(req.query && req.query.offset) });
      // Security (private views): a browser, or anything in between, keeps no copy
      return isHidden(view, source) ? { status: 200, headers: { "cache-control": "private, no-store" }, body: results } : results;
    },
    /**
     * Implements operation viewsDownload.
     *
     * Everything a view matches as a spreadsheet (CSV), however many it shows on a page, when the view allows it. For people who can edit the site.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id
     * @returns {Promise<object>}  { name, type, content }, a 403, a 404, or a 409 when the view does not allow it
     */
    async viewsDownload(ctx, req) {
      if (!isEditor(ctx.user)) return bad(403, "Only site editors can download a view");
      const view = await find(ctx, req.params.id);
      const source = view && (await sourcesOf(ctx)).find((s) => s.id === view.source);
      if (!source) return bad(404, "Nothing to show");
      if (!view.download) return bad(409, "This view is not set to be downloaded");
      const { fields, records } = await run(ctx, { ...view, filters: view.filters.filter((f) => f.value !== THIS_PAGE), paging: false }, source, { most: Infinity });
      const name = lower(view.title).replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "") || "view";
      return { status: 200, headers: { "cache-control": "private, no-store" }, body: { name: `${name}.csv`, type: "text/csv", content: sheet(fields, records) } };
    },
    /**
     * Implements operation viewsMissing.
     *
     * Why a page shows nothing for a view, so someone editing it can be told: the plugin that ships it or its source is off, or it was deleted.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id
     * @returns {Promise<object>}  { reason: none | plugin | deleted, plugin?: { id, title } }
     */
    async viewsMissing(ctx, req) {
      const view = await find(ctx, req.params.id);
      if (view) {
        if ((await sourcesOf(ctx)).some((s) => s.id === view.source)) return { reason: "none" };
        const id = view.source.split(".")[0];
        return { reason: "plugin", plugin: view.sourcePlugin || { id, title: view.shipped && view.shipped.plugin === id ? view.shipped.title : id } };
      }
      const by = await ctx.entities.shippedBy("view", lower(text(req.params.id)));
      return by ? { reason: "plugin", plugin: { id: by.plugin, title: by.title } } : { reason: "deleted" };
    },
    /**
     * Implements operation viewsPreview.
     *
     * Runs a view that is not saved, for the builder's live preview. The records are what a visitor would see.
     *
     * @param {object} ctx
     * @param {object} req  req.body: the view, and page: the page to show it as on
     * @returns {Promise<object>}  as viewsResults, or a 422 saying what is wrong
     */
    async viewsPreview(ctx, req) {
      const body = isObject(req.body) ? req.body : {};
      const { view, message } = checked({ ...body, title: text(body.title) || "Preview" });
      if (!view) return bad(422, message);
      const source = (await sourcesOf(ctx)).find((s) => s.id === view.source);
      if (!source) return bad(422, "That source is not available; turn on the plugin that offers it");
      const wrong = misfit(view, source) || (await misshown(ctx, view, source, view.display));
      return wrong ? bad(422, wrong) : run(ctx, view, source, { page: text(body.page) });
    },
  },
  contracts: {
    "views.snapshots": {
      /**
       * Implements contract views.snapshots, operation write.
       *
       * Writes the files static copies read again. A source calls it when its records changed without a page being saved.
       *
       * @param {object} ctx
       * @returns {Promise<object>}  { written }
       */
      write: async (ctx) => ({ written: await writeFiles(ctx) }),
    },
  },
  hooks: {
    /**
     * Implements hook entity.before.create.
     *
     * Holds every new view to the same rules, whoever writes it: a title, a source, whole filters, a known display.
     *
     * @param {object} ctx  ctx.subject: the view
     * @returns {Promise<object>}  the view, cleaned
     */
    "entity.before.create": async (ctx) => guard(ctx),
    /**
     * Implements hook entity.before.update.
     *
     * Holds a changed view to the same rules as a new one.
     *
     * @param {object} ctx  ctx.subject: the view
     * @returns {Promise<object>}  the view, cleaned
     */
    "entity.before.update": async (ctx) => guard(ctx),
    /**
     * Implements hook entity.after.create.
     *
     * Notes that a record views can use was added, so the files static copies read are written again.
     *
     * @param {object} ctx
     * @returns {Promise<void>}
     */
    "entity.after.create": async (ctx) => { await follow(ctx); },
    /**
     * Implements hook entity.after.update.
     *
     * Writes the files static copies read, so they show the view, or the records it lists, as they are now.
     *
     * @param {object} ctx
     * @returns {Promise<void>}
     */
    "entity.after.update": async (ctx) => { await follow(ctx); },
    /**
     * Implements hook entity.after.delete.
     *
     * Empties a deleted view's file, so a static copy shows nothing in its place, and takes a deleted record out of the others.
     *
     * @param {object} ctx
     * @returns {Promise<void>}
     */
    "entity.after.delete": async (ctx) => { await follow(ctx); },
    /**
     * Implements hook transaction.before.end.
     *
     * Writes the files static copies read once, however many records views can use were saved together.
     *
     * @param {object} ctx  ctx.subject: the transaction
     * @returns {Promise<void>}
     */
    "transaction.before.end": async (ctx) => { if (ctx.subject.marks.viewsFiles) await writeFiles(ctx); },
    /**
     * Implements hook rebuild.after.
     *
     * Writes the results of every view a page or region shows, for copies of the site with no server.
     *
     * @param {object} ctx
     * @returns {Promise<void>}
     */
    "rebuild.after": async (ctx) => { await writeFiles(ctx); },
    /**
     * Implements hook plugin.after.enable.
     *
     * A plugin that ships views or offers a source is on: the files are written again with what it brought.
     *
     * @param {object} ctx
     * @returns {Promise<void>}
     */
    "plugin.after.enable": async (ctx) => { await writeFiles(ctx); },
    /**
     * Implements hook plugin.after.disable.
     *
     * A plugin's views and sources are gone: the files of views that needed them are emptied.
     *
     * @param {object} ctx
     * @returns {Promise<void>}
     */
    "plugin.after.disable": async (ctx) => { if (ctx.subject.id !== "views") await writeFiles(ctx, ctx.subject.id); },
    /**
     * Implements hook plugin.after.upgrade.
     *
     * A new version may ship its views changed: the files are written again.
     *
     * @param {object} ctx
     * @returns {Promise<void>}
     */
    "plugin.after.upgrade": async (ctx) => { await writeFiles(ctx); },
  },
};
