// SCORM courses (Node). Mirrored in src/php/Plugin.php; both write identical files.
// A package is unpacked as it is, in the plugin's package folder, plus two files: hax-scorm.json, what the player needs to know,
// and hax-scorm-api.js, the SCORM API, which every page of the course loads first. Core serves it all in an origin of
// its own (unpacksPackages in plugin.yaml), so nothing here has to trust what a package holds.
import { createHash } from "node:crypto";

const FOLDER = "files/haxcms-managed/packages/scorm";
const API = "hax-scorm-api.js";
const INFO = "hax-scorm.json";
const PAGE = /\.html?$/i;

const bad = (status, error) => ({ status, body: { error } });
const sha = (s) => createHash("sha256").update(s).digest("hex");
const base64 = (s, encoding) => Buffer.from(s, encoding).toString("base64");

// ---- imsmanifest.xml ----
/** Text of the manifest: the references XML has, decoded; white space as one space; at most 200 characters. */
function text(s) {
  const named = { lt: "<", gt: ">", quot: '"', apos: "'", amp: "&" };
  return [...String(s).replace(/<!\[CDATA\[([\s\S]*?)\]\]>/g, "$1").replace(/&(#[0-9]{1,7}|#x[0-9a-fA-F]{1,6}|lt|gt|quot|apos|amp);/g, (all, name) => {
    if (named[name]) return named[name];
    const code = name[1] === "x" ? parseInt(name.slice(2), 16) : parseInt(name.slice(1), 10);
    return code > 31 && code <= 0x10ffff && !(code >= 0xd800 && code <= 0xdfff) ? String.fromCodePoint(code) : " ";
  }).replace(/[ \t\r\n]+/g, " ").replace(/^ | $/g, "")].slice(0, 200).join("");
}
/** The manifest without its comments; one that never ends takes the rest with it. */
const uncommented = (xml) => String(xml).split("<!--").map((part, i) => { if (i === 0) return part; const end = part.indexOf("-->"); return end < 0 ? "" : part.slice(end + 3); }).join("");
/** The attributes of a tag by lower-case name without its prefix: adlcp:scormType is scormtype. */
function attributes(s) {
  const out = {};
  for (const m of String(s).matchAll(/([A-Za-z_][\w.-]*:)?([A-Za-z_][\w.-]*)\s*=\s*(?:"([^"]*)"|'([^']*)')/g)) {
    if (m[1] !== "xmlns:") out[m[2].toLowerCase()] = text(m[3] !== undefined ? m[3] : m[4]);
  }
  return out;
}
/** Every opening tag of one name, any prefix, in order: [{ at, end, attrs }]. */
const tags = (xml, name) => [...xml.matchAll(new RegExp(`<(?:[A-Za-z_][\\w.-]*:)?${name}(?=[\\s/>])([^<>]*)>`, "gi"))].map((m) => ({ at: m.index, end: m.index + m[0].length, attrs: attributes(m[1]) }));
/** The text of the first element of one name, "" when there is none. */
function first(xml, name) {
  const m = new RegExp(`<(?:[A-Za-z_][\\w.-]*:)?${name}(?:\\s[^<>]*)?>\\s*(<!\\[CDATA\\[[\\s\\S]*?\\]\\]>|[^<]*)`, "i").exec(xml);
  return m ? text(m[1]) : "";
}
/** A path in the package: its parts joined, with %20 and the like as what they stand for; null when it leaves it. */
function join(...parts) {
  let p = parts.join("");
  try { p = decodeURIComponent(p); } catch { /* not an encoded path: as it is */ }
  const out = [];
  for (const x of p.split("/")) {
    if (x === "..") { if (out.length === 0) return null; out.pop(); } else if (x !== "" && x !== ".") out.push(x);
  }
  return out.join("/");
}

/**
 * What a manifest says: { title, version, launch, query, mastery, launchData }, or { error } for one this plugin cannot
 * play. One lesson only: the parts of a course with several are chosen by rules a platform has to run.
 */
export function readManifest(source) {
  const xml = uncommented(source);
  if (tags(xml, "manifest").length === 0) return { error: "This zip has no readable imsmanifest.xml, so it is not a SCORM package" };
  if (/common cartridge/i.test(first(xml, "schema"))) return { error: "This is a course export (Common Cartridge), not a SCORM package. Import it as a new site from the workbench." };
  const version = /^\s*1\.[012]/.test(first(xml, "schemaversion")) || (first(xml, "schemaversion") === "" && /adlcp_rootv1p2/.test(xml)) ? "1.2" : "2004";

  const base = [tags(xml, "manifest")[0], tags(xml, "resources")[0]].map((t) => (t && t.attrs.base) || "").join("");
  const resources = {};
  for (const r of tags(xml, "resource")) if (r.attrs.identifier && r.attrs.href) resources[r.attrs.identifier] = r.attrs;

  const orgs = tags(xml, "organization");
  const chosen = tags(xml, "organizations")[0];
  const org = orgs.find((o) => chosen && o.attrs.identifier === chosen.attrs.default) || orgs[0];
  const close = org ? xml.slice(org.end).search(/<\/(?:[A-Za-z_][\w.-]*:)?organization\s*>/i) : -1;
  const outline = org ? (close < 0 ? xml.slice(org.end) : xml.slice(org.end, org.end + close)) : "";
  const items = tags(outline, "item");
  const lessons = items.map((item, i) => ({ item: item.attrs, own: outline.slice(item.end, i + 1 < items.length ? items[i + 1].at : undefined) })).filter((x) => resources[x.item.identifierref]);
  const different = new Set(lessons.map((x) => x.item.identifierref));
  if (different.size > 1) return { error: `This package has ${different.size} lessons. Only packages with one lesson can be added: export each lesson on its own.` };

  const all = Object.values(resources);
  const lesson = lessons[0] || { item: {}, own: "" };
  const resource = resources[lesson.item.identifierref] || all.find((r) => r.scormtype === "sco") || all[0];
  if (!resource) return { error: "The package names no page to start with, so there is nothing to play" };
  if (/^(?:[a-z][a-z0-9+.-]*:|\/\/)/i.test(resource.href)) return { error: "The package starts on another website, so it cannot be kept on this one" };

  const m = /^([^?#]*)(.*)$/.exec(resource.href);
  const launch = join(base, resource.base || "", m[1]);
  if (!launch) return { error: "The package's first page is outside the package" };
  // an item's parameters follow the address, as both versions put it: "?a=b", "#x" or "a=b"
  let query = m[2];
  const more = lesson.item.parameters || "";
  if (more.startsWith("#")) query += query.includes("#") ? "" : more;
  else if (more.replace(/^[?&]+/, "") !== "") query += (query.includes("?") ? "&" : "?") + more.replace(/^[?&]+/, "");
  const passing = first(lesson.own, version === "1.2" ? "masteryscore" : "minNormalizedMeasure");
  return {
    title: first(lesson.own, "title") || first(outline, "title") || "Course",
    version,
    launch,
    query,
    mastery: /^-?\d+(\.\d+)?$/.test(passing) ? passing : "",
    launchData: first(lesson.own, "dataFromLMS"),
  };
}

/** A page with the API as the first script it runs. Bytes in, bytes out: the page's own encoding is not touched. */
function withApi(page, src, whole) {
  const script = `<script src="${src}"></script>`;
  for (const re of [/<head(?:\s[^<>]*)?>/i, /<html(?:\s[^<>]*)?>/i]) {
    const m = re.exec(page);
    if (m) return page.slice(0, m.index + m[0].length) + script + page.slice(m.index + m[0].length);
  }
  if (!whole) return null; // a piece of markup the course loads itself
  const m = /^\s*<!doctype[^<>]*>/i.exec(page);
  return m ? m[0] + script + page.slice(m[0].length) : script + page;
}

const newest = (list) => [...list].sort((a, b) => (a.added < b.added ? 1 : a.added > b.added ? -1 : 0));

const plugin = {
  operations: {
    /**
     * Implements operation scormList.
     *
     * The packages on this site, for the editor's "Add SCORM course" program.
     *
     * @param {object} ctx
     * @returns {Promise<object>}  { items }, newest first.
     */
    async scormList(ctx) {
      return { items: newest((await ctx.storage.read("packages")) || []) };
    },
    /**
     * Implements operation scormAdd.
     *
     * Reads the manifest of an uploaded zip, unpacks it into a folder of its own and gives its pages the SCORM API. One
     * transaction: when anything fails, nothing of the package stays.
     *
     * @param {object} ctx
     * @param {object} req  req.body.file: the zip, as files/<path>.
     * @returns {Promise<object>}  the package with its warnings, or a 422 response that says what is wrong.
     */
    async scormAdd(ctx, req) {
      const source = String((req.body && req.body.file) || "").replace(/^\/+/, "");
      if (!/^files\/.+\.zip$/i.test(source)) return bad(422, "Choose a .zip file");
      const zip = { file: source };
      let entries;
      try {
        entries = Object.keys(await ctx.archive.list(zip));
      } catch {
        return bad(422, "That file could not be opened as a zip");
      }
      // the manifest is at the top, or one folder down when a folder was zipped instead of what is in it
      const manifest = entries.filter((e) => /^(?:[^/]+\/)?imsmanifest\.xml$/i.test(e)).sort((a, b) => a.length - b.length || (a < b ? -1 : 1))[0];
      if (!manifest) return bad(422, "This zip has no imsmanifest.xml, so it is not a SCORM package");
      const xml = Object.values(await ctx.archive.read(zip, { match: `^${manifest.replace(/[^A-Za-z0-9/]/g, "\\$&")}$` }))[0];
      const about = readManifest(xml);
      if (about.error) return bad(422, about.error);
      const top = manifest.slice(0, manifest.lastIndexOf("/") + 1);
      const launch = top + about.launch;
      if (!entries.includes(launch)) return bad(422, `The package's first page, ${about.launch}, is not in the zip`);

      const hash = sha(xml).slice(0, 12);
      const id = sha(`${source}|${ctx.now()}|${hash}`).slice(0, 12);
      const to = `${FOLDER}/${id}`;
      let written, pages;
      try {
        written = await ctx.archive.extract(zip, { to });
        pages = await ctx.archive.read(zip, { match: "\\.[hH][tT][mM][lL]?$", binary: true });
      } catch (e) {
        ctx.log.warn(`${source} could not be unpacked`, { reason: e.message });
        return ctx.veto("This package is too large or damaged and could not be unpacked", 422);
      }
      if (written.files[`${to}/${launch}`] === undefined) return ctx.veto(`The package's first page, ${about.launch}, has a name this site cannot keep. Use letters, digits, dots, dashes and underscores.`, 422);

      const warnings = [];
      for (const [entry, data] of Object.entries(pages)) {
        if (!PAGE.test(entry) || written.files[`${to}/${entry}`] === undefined) continue;
        const page = Buffer.from(data, "base64").toString("latin1");
        const starts = entry === launch;
        if (page.startsWith("\xff\xfe") || page.startsWith("\xfe\xff")) {
          if (starts) return ctx.veto("The package's first page is saved as UTF-16. Save it as UTF-8 and add the package again.", 422);
          continue;
        }
        if (starts && /<i?frame[\s>]/i.test(page)) warnings.push("This course shows its pages in frames. Courses run apart from your site to keep it safe, and one that reaches between its frames may not play. Try it before you share it.");
        const out = withApi(page, "../".repeat(entry.split("/").length - 1) + API, starts);
        if (out !== null) await ctx.files.put(`${to}/${entry}`, base64(out, "latin1"));
      }
      const left = written.skipped.map((s) => s.entry).filter((e) => !/(^|\/)(\.|__MACOSX\/)/.test(e));
      if (left.length > 0) warnings.push(`${left.length} ${left.length === 1 ? "file was" : "files were"} left out because of ${left.length === 1 ? "its name" : "their names"}: ${left.slice(0, 5).join(", ")}${left.length > 5 ? " and more" : ""}. Use letters, digits, dots, dashes and underscores.`);

      await ctx.files.put(`${to}/${API}`, base64(await ctx.package.read(`data/${API}`), "utf8"));
      const info = { id, title: about.title, version: about.version, launch, query: about.query, hash, mastery: about.mastery, launchData: about.launchData };
      await ctx.files.put(`${to}/${INFO}`, base64(JSON.stringify(info), "utf8"));

      const files = [...Object.keys(written.files), `${to}/${API}`, `${to}/${INFO}`].sort();
      const item = { id, title: about.title, version: about.version, launch, files: files.length, bytes: Object.values(written.files).reduce((n, b) => n + b, 0), added: new Date(ctx.now()).toISOString(), source: source.slice("files/".length) };
      await ctx.storage.update("packages", (list) => [...(list || []), item]);
      await ctx.storage.update("contents", (all) => ({ ...(all || {}), [id]: files }));
      return { ...item, warnings };
    },
    /**
     * Implements operation scormRemove.
     *
     * Removes packages and every file unpacked for them. A page that still shows one says it is not there.
     *
     * @param {object} ctx
     * @param {object} req  req.body.ids: the packages to remove.
     * @returns {Promise<object>}  { removed, message }
     */
    async scormRemove(ctx, req) {
      const ids = (Array.isArray(req.body && req.body.ids) ? req.body.ids : []).map(String);
      const gone = ((await ctx.storage.read("packages")) || []).filter((p) => ids.includes(p.id)).map((p) => p.id);
      const contents = (await ctx.storage.read("contents")) || {};
      for (const id of gone) {
        for (const file of contents[id] || []) if (file.startsWith(`${FOLDER}/${id}/`)) await ctx.files.remove(file);
      }
      await ctx.storage.update("packages", (list) => (list || []).filter((p) => !gone.includes(p.id)));
      await ctx.storage.update("contents", (all) => Object.fromEntries(Object.entries(all || {}).filter(([id]) => !gone.includes(id))));
      return { removed: gone.length, message: `Removed ${gone.length} ${gone.length === 1 ? "course" : "courses"}` };
    },
    /**
     * Implements operation scormScreen.
     *
     * The screen Configure opens: every package, its size and when it was added, to remove the ones not used.
     *
     * @param {object} ctx
     * @returns {Promise<object>}  a screen document (schema/admin-screen.schema.json).
     */
    async scormScreen(ctx) {
      const { items } = await plugin.operations.scormList(ctx);
      return {
        title: "Courses on this site",
        description: "To add one, open Merlin while editing a page and choose Add SCORM course.",
        blocks: [
          {
            type: "table",
            caption: "SCORM courses",
            columns: [{ key: "title", label: "Course" }, { key: "version", label: "SCORM" }, { key: "size", label: "Size" }, { key: "added", label: "Added", kind: "time" }, { key: "source", label: "File" }],
            rows: items.map((p) => ({ id: p.id, title: p.title, version: p.version, size: `${(Math.max(1, Math.round(p.bytes / 104857.6)) / 10).toFixed(1)} MB`, added: p.added, source: p.source })),
            rowKey: "id",
            select: true,
            empty: "No courses yet.",
          },
          { type: "actions", items: [{ id: "remove", label: "Remove", icon: "icons:delete", variant: "danger", operation: "scormRemove", selection: "required", confirm: "Remove the checked courses? Pages that show them will say the course is not available." }] },
        ],
      };
    },
  },
};
export default plugin;
