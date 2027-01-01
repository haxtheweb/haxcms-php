// Reference implementation of the HAX backend platform contract (spec/13), in memory.
// It loads plugin folders (tiers, validation, deployment config, dependencies, conflicts, requirements),
// enforces route security from each plugin's OpenAPI document, dispatches hooks (priority, cascade, entity
// inheritance, aliases, config scope, veto, timeouts, discard on error or invalid return, overwrite warnings),
// runs the render pipeline and transactions, and builds the ctx object. Plugin code runs in Node directly, or in
// PHP through harness/php/bridge.php, so the same cases can run against both runtimes.
// It is a test double for plugins and for the spec, not a server: no HTTP, no disk writes, no network.
import { webmcpTool } from "./webmcp-tools.mjs";
import { xapiEntry } from "./xapi-vocabulary.mjs";
import { readFileSync, existsSync, mkdtempSync, readdirSync, statSync, mkdirSync, writeFileSync, rmSync, realpathSync, openSync, readSync, fstatSync, closeSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve, dirname, normalize, sep } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";
import { spawnSync, spawn } from "node:child_process";
import { inflateRawSync } from "node:zlib";
import { createHash } from "node:crypto";
import { isGzip, scanTarGz } from "./tar.mjs";
import { parse } from "yaml";
import { validateManifest } from "../scripts/manifest-schema.mjs";
import { backendNeeds, targetFit, targetSummary, TARGETS } from "../scripts/backend-needs.mjs";
// imported, not read from disk, so a bundle (haxcms-browser's Worker, where import.meta.url is empty) carries them
import CORE_CONTRACTS_FILE from "../schema/core-contracts.json" with { type: "json" };
import CORE_HOOKS from "../schema/hook-contracts.json" with { type: "json" };
import SPEC_PACKAGE from "../package.json" with { type: "json" };
import TRACE_CALLERS from "../schema/trace-callers.json" with { type: "json" };

// this module's folder, only where the PHP bridge needs it (Node on disk)
const here = () => dirname(fileURLToPath(import.meta.url));
const readAny = (p) => (p.endsWith(".json") ? JSON.parse(readFileSync(p, "utf8")) : parse(readFileSync(p, "utf8")));
const CORE_CONTRACTS = CORE_CONTRACTS_FILE.contracts;
// core's Markdown renderer for import.file (coreImportFile), made on first use
let coreMarkdown = null;
// the primary key of a shipped record (spec/04, Shipped records)
const RECORD_UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
// a plugin's config/admin.yaml as the registry serves it (schema/admin.schema.json): panel title and group, screen
// operation or element, nothing else; null when it has none
const adminOf = (a) => {
  if (!a || typeof a !== "object") return null;
  const out = {};
  if (a.panel && typeof a.panel.title === "string") out.panel = { title: a.panel.title, ...(typeof a.panel.group === "string" ? { group: a.panel.group } : {}) };
  if (a.screen && typeof a.screen.operation === "string") out.screen = { operation: a.screen.operation };
  else if (a.screen && typeof a.screen.element === "string") out.screen = { element: a.screen.element };
  return Object.keys(out).length ? out : null;
};
// core's shared HTML-to-pages step (haxcms-nodejs importHtmlToItems): site splits at the highest heading level and its
// next level; branch at the highest level only; page keeps one page. Text before the first heading becomes a page
// titled after the file, so nothing is lost.
// Plain text from markup for titles and slugs (never rendered as HTML): strip tags until nothing changes, then drop
// any stray "<" so no fragment of a tag survives.
const stripTags = (h) => { let s = String(h), prev; do { prev = s; s = s.replace(/<[^>]*>/g, ""); } while (s !== prev); return s.replace(/</g, ""); };
const slugify = (t) => stripTags(String(t).toLowerCase()).replace(/&[a-z#0-9]+;/g, "").replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "") || "page";
const textOf = (h) => stripTags(h).replace(/\s+/g, " ").trim();
// request headers as a plain object with lower-case names, whether given as an object, a Map/Headers or pairs
const headerMap = (h) => {
  if (!h) return {};
  const pairs = typeof h.entries === "function" && !Array.isArray(h) ? [...h.entries()] : Array.isArray(h) ? h : Object.entries(h);
  return Object.fromEntries(pairs.map(([k, v]) => [String(k).toLowerCase(), String(v)]));
};
export function outlineFromHtml(html, { method = "site", parentId = null, titleValue = "import" } = {}) {
  const items = [];
  const add = (title, content, parent, slug, indent = 0) => { const it = { id: `item-${items.length + 1}`, title, slug, parent, order: items.filter((x) => x.parent === parent).length, indent, content: content.trim() || "<p></p>" }; items.push(it); return it; };
  const levels = [1, 2, 3, 4].filter((n) => new RegExp(`<h${n}[\\s>]`, "i").test(html));
  if (method === "page" || !levels.length) { add(titleValue, html, parentId, slugify(titleValue)); return items; }
  const top = levels[0], child = method === "site" && top < 4 ? top + 1 : null;
  const parts = html.split(new RegExp(`(?=<h${top}[\\s>])`, "i"));
  if (!new RegExp(`^<h${top}[\\s>]`, "i").test(parts[0])) { const pre = parts.shift(); if (textOf(pre)) add(titleValue, pre, parentId, slugify(titleValue)); }
  for (const part of parts) {
    const m = new RegExp(`^<h${top}[^>]*>([\\s\\S]*?)</h${top}>`, "i").exec(part);
    const body = part.slice(m[0].length);
    const title = textOf(m[1]) || titleValue;
    if (!child) { add(title, body, parentId, slugify(title)); continue; }
    const kids = body.split(new RegExp(`(?=<h${child}[\\s>])`, "i"));
    const root = add(title, new RegExp(`^<h${child}[\\s>]`, "i").test(kids[0]) ? "" : kids.shift(), parentId, slugify(title));
    for (const k of kids) {
      const km = new RegExp(`^<h${child}[^>]*>([\\s\\S]*?)</h${child}>`, "i").exec(k);
      if (!km) continue;
      const kt = textOf(km[1]) || title;
      add(kt, k.slice(km[0].length), root.id, `${root.slug}/${slugify(kt)}`, 1);
    }
  }
  return items;
}
// ctx.archive (spec/13): a bounded reader of zips, and of gzipped tars (tar.mjs), core owns, so importers of docx, pptx, xlsx and site exports do not each
// ship their own (and their own zip-bomb mistakes). An archive is a base64 string, a file entry from input.files
// ({ name, data } or { name, upload }), or a path on disk (core's own use). An upload is read from the file core
// saved it to, a part at a time, so the archive is never held in memory as a whole (haxtheweb/issues/3493).
export const ZIP_LIMITS = Object.freeze({
  maxEntries: 5000,
  // what one read hands back in memory (text, or base64 with binary)
  maxBytes: 100 * 1024 * 1024,
  // one entry, however it is read or streamed
  maxEntryBytes: 1024 * 1024 * 1024,
  // an entry that expands this many times over, past 1 MB, is taken for a zip bomb and refused
  maxRatio: 200,
  // everything one archive.extract writes to a site's files/
  maxExtractBytes: 1024 * 1024 * 1024,
});
const RATIO_FLOOR = 1024 * 1024;

/** Random access to an archive: { size, read(offset, length) -> Buffer, close() }. */
function zipReader(source) {
  if (Buffer.isBuffer(source)) {
    return { size: source.length, read: (o, n) => source.subarray(o, Math.min(o + n, source.length)), close() {} };
  }
  if (source && typeof source === "object" && typeof source.path === "string") {
    let fs;
    try { fs = { openSync, readSync, fstatSync, closeSync }; } catch { fs = null; }
    if (!fs || typeof fs.openSync !== "function") return zipReader(readFileSync(source.path));
    const fd = fs.openSync(source.path, "r");
    const size = fs.fstatSync(fd).size;
    return {
      size,
      read: (o, n) => { const len = Math.max(0, Math.min(n, size - o)); const b = Buffer.alloc(len); let got = 0; while (got < len) { const r = fs.readSync(fd, b, got, len - got, o + got); if (r <= 0) break; got += r; } return got === len ? b : b.subarray(0, got); },
      close: () => { try { fs.closeSync(fd); } catch { /* closed already */ } },
    };
  }
  return zipReader(Buffer.from(String(source || ""), "base64"));
}

/** The central directory: [{ name, method, csize, usize, off }] (directories left out). */
function zipIndex(r, maxEntries) {
  const head = r.read(0, 4);
  if (r.size < 22 || head.length < 4 || head.readUInt32LE(0) !== 0x04034b50) throw new Error("not a zip archive");
  const tailLen = Math.min(r.size, 65557);
  const tail = r.read(r.size - tailLen, tailLen);
  let eocd = -1;
  for (let i = tail.length - 22; i >= 0; i--) if (tail.readUInt32LE(i) === 0x06054b50) { eocd = i; break; }
  if (eocd < 0) throw new Error("zip archive has no central directory");
  let count = tail.readUInt16LE(eocd + 10);
  let cdSize = tail.readUInt32LE(eocd + 12);
  let cdOff = tail.readUInt32LE(eocd + 16);
  // Zip64 end of central directory (a 4 GB archive, or one Canvas wrote with Zip64 fields): its locator sits just before
  if ((cdOff === 0xffffffff || count === 0xffff || cdSize === 0xffffffff) && eocd >= 20 && tail.readUInt32LE(eocd - 20) === 0x07064b50) {
    const z = r.read(Number(tail.readBigUInt64LE(eocd - 12)), 56);
    if (z.length === 56 && z.readUInt32LE(0) === 0x06064b50) { count = Number(z.readBigUInt64LE(32)); cdSize = Number(z.readBigUInt64LE(40)); cdOff = Number(z.readBigUInt64LE(48)); }
  }
  if (count > maxEntries) throw new Error(`zip archive has ${count} entries (limit ${maxEntries})`);
  const cd = r.read(cdOff, cdSize);
  const out = [];
  let p = 0;
  for (let n = 0; n < count; n++) {
    if (p + 46 > cd.length || cd.readUInt32LE(p) !== 0x02014b50) throw new Error("corrupt zip central directory");
    const method = cd.readUInt16LE(p + 10), csize32 = cd.readUInt32LE(p + 20), usize32 = cd.readUInt32LE(p + 24);
    const nlen = cd.readUInt16LE(p + 28), elen = cd.readUInt16LE(p + 30), clen = cd.readUInt16LE(p + 32), off32 = cd.readUInt32LE(p + 42);
    const name = cd.toString("utf8", p + 46, p + 46 + nlen);
    // Zip64 (Canvas course exports use it even for small files): a 32-bit field of 0xffffffff means the real value is
    // in the extra field 0x0001, in the order uncompressed size, compressed size, local header offset
    let usize = usize32, csize = csize32, off = off32;
    if (usize32 === 0xffffffff || csize32 === 0xffffffff || off32 === 0xffffffff) {
      let x = p + 46 + nlen;
      const xEnd = x + elen;
      while (x + 4 <= xEnd) {
        const id = cd.readUInt16LE(x), len = cd.readUInt16LE(x + 2);
        if (id === 0x0001) {
          let q = x + 4;
          if (usize32 === 0xffffffff) { usize = Number(cd.readBigUInt64LE(q)); q += 8; }
          if (csize32 === 0xffffffff) { csize = Number(cd.readBigUInt64LE(q)); q += 8; }
          if (off32 === 0xffffffff) off = Number(cd.readBigUInt64LE(q));
          break;
        }
        x += 4 + len;
      }
    }
    p += 46 + nlen + elen + clen;
    if (!name.endsWith("/")) out.push({ name, method, csize, usize, off });
  }
  return out;
}

/** Refuses an entry too large on its own, or one that expands like a zip bomb. */
function guardEntry(e, { maxEntryBytes = ZIP_LIMITS.maxEntryBytes, maxRatio = ZIP_LIMITS.maxRatio } = {}) {
  if (e.usize > maxEntryBytes) throw new Error(`zip entry ${e.name} expands beyond ${maxEntryBytes} bytes`);
  if (e.usize > RATIO_FLOOR && e.usize > e.csize * maxRatio) throw new Error(`zip entry ${e.name} expands more than ${maxRatio} times; refused as a zip bomb`);
  if (e.method !== 0 && e.method !== 8) throw new Error(`zip entry ${e.name} uses unsupported compression ${e.method}`);
}

/** Where an entry's data starts: after its local header (whose name and extra lengths can differ from the directory's). */
function dataStart(r, e) {
  const h = r.read(e.off, 30);
  if (h.length < 30 || h.readUInt32LE(0) !== 0x04034b50) throw new Error(`zip entry ${e.name} has no local header`);
  return e.off + 30 + h.readUInt16LE(26) + h.readUInt16LE(28);
}

/** An archive argument as zipReader takes it: a file entry from input.files resolves its upload through `uploads`. */
export function zipSource(source, uploads = null) {
  if (source && typeof source === "object" && !Buffer.isBuffer(source)) {
    if (typeof source.upload === "string" && source.upload !== "") {
      const path = uploads && typeof uploads.get === "function" ? uploads.get(source.upload) : null;
      if (!path) throw new Error("the uploaded file is no longer available");
      return { path };
    }
    if (typeof source.path === "string") return { path: source.path };
    return String(source.data || "");
  }
  return source;
}

/**
 * ctx.upload.text (spec/13): an uploaded file as text, for one that is no archive (a WordPress export). `source` is a
 * file entry from input.files, { name, data } or { name, upload }. A file over maxBytes, or one that is not UTF-8, is
 * refused, so both runtimes hand a plugin the same text or none; a byte order mark is left out.
 */
export function readUploadText(source, uploads = null, { maxBytes = ZIP_LIMITS.maxBytes } = {}) {
  if (!source || typeof source !== "object" || (typeof source.upload !== "string" && typeof source.data !== "string")) throw new Error("upload.text takes a file from input.files");
  const { upload, data } = source;
  const r = zipReader(zipSource(typeof upload === "string" && upload !== "" ? { upload } : { data }, uploads));
  try {
    if (r.size > maxBytes) throw new Error(`the uploaded file is larger than ${maxBytes} bytes`);
    try { return new TextDecoder("utf-8", { fatal: true }).decode(r.read(0, r.size)); } catch { throw new Error("the uploaded file is not UTF-8 text"); }
  } finally { r.close(); }
}

/** ctx.archive.read: { path: utf8 text } (or base64 with binary) for entries whose path matches `match`. */
export function readZip(source, { match = ".*", maxEntries = ZIP_LIMITS.maxEntries, maxBytes = ZIP_LIMITS.maxBytes, maxEntryBytes, maxRatio, binary = false } = {}) {
  const r = zipReader(source);
  try {
    const re = new RegExp(match);
    const out = {};
    let total = 0;
    for (const e of zipIndex(r, maxEntries)) {
      if (!re.test(e.name)) continue;
      guardEntry(e, { maxEntryBytes, maxRatio });
      total += e.usize;
      if (total > maxBytes) throw new Error(`zip archive expands beyond ${maxBytes} bytes`);
      const raw = r.read(dataStart(r, e), e.csize);
      const data = e.method === 0 ? raw : inflateRawSync(raw, { maxOutputLength: Math.max(e.usize, 1) });
      out[e.name] = data.toString(binary ? "base64" : "utf8");
    }
    return out;
  } finally { r.close(); }
}

/** ctx.archive.list: { path: expanded size } for entries whose path matches `match`; nothing is decompressed. */
export function listZip(source, { match = ".*", maxEntries = ZIP_LIMITS.maxEntries } = {}) {
  const r = zipReader(source);
  try {
    const re = new RegExp(match);
    const out = {};
    for (const e of zipIndex(r, maxEntries)) if (re.test(e.name)) out[e.name] = e.usize;
    return out;
  } finally { r.close(); }
}

/**
 * The entries ctx.archive.extract would write, in archive order: [{ entry, path, size }] for the ones it writes under
 * `to`, and [{ entry, reason }] for the ones it leaves out. Nothing is decompressed. An entry is left out, never
 * renamed, when its relative path climbs out of `to`, is absolute, uses a backslash, has a part starting with a dot,
 * carries an extension a server may run, or uses a character a site file may not (spec/13, archive.extract).
 */
export function planZipExtract(source, to, opts = {}) {
  const r = zipReader(source);
  try { return planExtract(zipIndex(r, opts.maxEntries ?? ZIP_LIMITS.maxEntries), to, opts); } finally { r.close(); }
}
function planExtract(entries, to, { match = ".*", maxTotalBytes = ZIP_LIMITS.maxExtractBytes } = {}, kind = "zip") {
  const re = new RegExp(match);
  const write = [], skipped = [];
  let total = 0;
  for (const e of entries) {
    if (!re.test(e.name)) continue;
    const reason = extractRefusal(e.name);
    if (reason) { skipped.push({ entry: e.name, reason }); continue; }
    total += e.usize;
    if (total > maxTotalBytes) throw new Error(`${kind} archive expands beyond ${maxTotalBytes} bytes`);
    write.push({ entry: e.name, path: `${to}/${e.name}`, size: e.usize });
  }
  return { write, skipped };
}

/** Why an entry may not become a site file (null when it may). */
function extractRefusal(name) {
  if (name.includes("\\")) return "path uses a backslash";
  if (name.startsWith("/") || /^[A-Za-z]:/.test(name)) return "path is absolute";
  const parts = name.split("/");
  if (parts.some((x) => x === ".." || x === "." || x === "")) return "path leaves the folder it is extracted to";
  if (parts.some((x) => x.startsWith("."))) return "a part of the path starts with a dot";
  if (parts[parts.length - 1].toLowerCase().split(".").slice(1).some((ext) => EXECUTABLE_FILE_EXTENSIONS.has(ext))) return "a server may run a file with this extension";
  if (!/^[A-Za-z0-9._/-]+$/.test(name)) return "path uses a character a site file may not";
  return null;
}

/**
 * Core's side of files: [{ path, entry }] (import.platform): one entry of an archive written to `dest`, read and
 * inflated a part at a time, so a large file never sits in memory. The same guards as archive.read, and the bytes
 * written are counted against the entry's stated size. Resolves to the number of bytes written.
 */
export async function extractZipEntry(source, name, dest, opts = {}) {
  const r = zipReader(source);
  try { return await writeZipEntry(r, zipIndex(r, opts.maxEntries ?? ZIP_LIMITS.maxEntries).find((x) => x.name === name), name, dest, opts); } finally { r.close(); }
}
async function writeZipEntry(r, e, name, dest, { maxEntryBytes, maxRatio } = {}) {
  let fd = null;
  try {
    if (!e) throw new Error(`the archive has no entry ${name}`);
    guardEntry(e, { maxEntryBytes, maxRatio });
    const { openSync: open, writeSync: write } = await import("node:fs");
    const { createInflateRaw } = await import("node:zlib");
    fd = open(dest, "w");
    let written = 0;
    const put = (chunk) => {
      written += chunk.length;
      if (written > e.usize) throw new Error(`zip entry ${name} expands beyond its stated size`);
      write(fd, chunk);
    };
    let at = dataStart(r, e);
    const end = at + e.csize;
    const STEP = 256 * 1024;
    if (e.method === 0) {
      while (at < end) { const n = Math.min(STEP, end - at); put(r.read(at, n)); at += n; }
    } else {
      const inflate = createInflateRaw();
      const done = new Promise((resolve, reject) => {
        inflate.on("data", (chunk) => { try { put(chunk); } catch (err) { inflate.destroy(err); } });
        inflate.on("error", reject);
        inflate.on("end", resolve);
      });
      const pump = async () => {
        while (at < end && !inflate.destroyed) {
          const n = Math.min(STEP, end - at);
          const chunk = r.read(at, n);
          at += n;
          if (!inflate.write(chunk)) await new Promise((ok) => { inflate.once("drain", ok); inflate.once("close", ok); });
        }
        if (!inflate.destroyed) inflate.end();
      };
      await Promise.all([pump(), done]);
    }
    if (written !== e.usize) throw new Error(`zip entry ${name} is ${written} bytes, not the ${e.usize} it states`);
    return written;
  } finally {
    if (fd !== null) { const { closeSync: close } = await import("node:fs"); try { close(fd); } catch { /* closed already */ } }
  }
}
/**
 * ctx.archive for either kind of archive: `zip(source)` answers for a zip, `tar(reader, opts)` for a gzipped tar. Which
 * one a file is comes from its first bytes, never its name.
 */
async function eitherArchive(source, opts, zip, tar) {
  const r = zipReader(source);
  try {
    if (!isGzip(r)) return await zip();
    return await tar(r, { maxEntries: opts.maxEntries ?? ZIP_LIMITS.maxEntries, maxRatio: opts.maxRatio ?? ZIP_LIMITS.maxRatio });
  } finally { r.close(); }
}
const guardTarEntry = (e, opts) => { const max = opts.maxEntryBytes ?? ZIP_LIMITS.maxEntryBytes; if (e.size > max) throw new Error(`tar entry ${e.name} is larger than ${max} bytes`); };

/**
 * An archive kept in another one (a Notion export is a zip of zips): `inside` is the path of its entry in `source`. It is
 * copied to a temporary file under the same per-entry guards as any entry, given to `run`, and removed. One level: what
 * `run` reads there is never opened as an archive in turn. Without `inside`, `run` gets the source as it is.
 */
export async function insideArchive(source, inside, opts, run) {
  if (inside === undefined || inside === null) return run(source);
  if (typeof inside !== "string" || inside === "") throw new Error("inside is the path of an archive in the archive");
  // a browser's file system starts without a folder for temporary files
  mkdirSync(tmpdir(), { recursive: true });
  const dir = mkdtempSync(join(tmpdir(), "hax-archive-"));
  try {
    const dest = join(dir, "inner");
    const [done] = await extractArchiveEntries(source, [{ entry: inside, dest }], opts);
    if (done.problem !== undefined) throw new Error(done.problem);
    return await run({ path: dest });
  } finally { rmSync(dir, { recursive: true, force: true }); }
}

/** ctx.archive.read: { path: utf8 text } (or base64 with binary) for entries whose path matches `match`. */
export function readArchive(source, opts = {}) {
  return eitherArchive(source, opts, () => readZip(source, opts), async (r, limits) => {
    const re = new RegExp(opts.match ?? ".*");
    const maxBytes = opts.maxBytes ?? ZIP_LIMITS.maxBytes;
    const out = {};
    let total = 0;
    await scanTarGz(r, (e) => {
      if (!re.test(e.name)) return null;
      guardTarEntry(e, opts);
      total += e.size;
      if (total > maxBytes) throw new Error(`tar archive expands beyond ${maxBytes} bytes`);
      const parts = [];
      return (part) => { if (part) parts.push(Buffer.from(part)); else out[e.name] = Buffer.concat(parts).toString(opts.binary ? "base64" : "utf8"); };
    }, limits);
    return out;
  });
}

const tarIndex = async (r, limits) => { const out = []; await scanTarGz(r, (e) => { out.push({ name: e.name, usize: e.size }); return null; }, limits); return out; };

/** ctx.archive.list: { path: expanded size } for entries whose path matches `match`. */
export function listArchive(source, opts = {}) {
  return eitherArchive(source, opts, () => listZip(source, opts), async (r, limits) => {
    const re = new RegExp(opts.match ?? ".*");
    return Object.fromEntries((await tarIndex(r, limits)).filter((e) => re.test(e.name)).map((e) => [e.name, e.usize]));
  });
}

/** planZipExtract for either kind of archive. */
export function planArchiveExtract(source, to, opts = {}) {
  return eitherArchive(source, opts, () => planZipExtract(source, to, opts), async (r, limits) => planExtract(await tarIndex(r, limits), to, opts, "tar"));
}

/**
 * Several entries of an archive written to disk, `wanted` being [{ entry, dest, inside? }]: core's side of files:
 * [{ path, entry, inside? }] (import.platform) and of archive.extract. A zip's list of entries, or a gzipped tar, is
 * read once for all of them, and an archive in the archive (`inside`) is copied out once for all of its entries.
 * Resolves to one result per wanted entry, in order: { entry, bytes } or { entry, problem }. One that fails does not stop
 * the others; an archive that can't be read at all is thrown.
 */
export async function extractArchiveEntries(source, wanted, opts = {}) {
  if (wanted.some((w) => w.inside !== undefined && w.inside !== null)) {
    const out = [];
    const groups = new Map();
    wanted.forEach((w, i) => { const key = w.inside ?? null; if (!groups.has(key)) groups.set(key, []); groups.get(key).push(i); });
    for (const [inside, at] of groups) {
      let done;
      try { done = await insideArchive(source, inside, opts, (inner) => extractArchiveEntries(inner, at.map((i) => ({ entry: wanted[i].entry, dest: wanted[i].dest })), opts)); } catch (e) { done = at.map((i) => ({ entry: wanted[i].entry, problem: e.message })); }
      at.forEach((i, n) => { out[i] = done[n]; });
    }
    return out;
  }
  return eitherArchive(source, opts, async () => {
    const out = [];
    const r = zipReader(source);
    try {
      const at = new Map();
      for (const e of zipIndex(r, opts.maxEntries ?? ZIP_LIMITS.maxEntries)) if (!at.has(e.name)) at.set(e.name, e);
      for (const { entry, dest } of wanted) { try { out.push({ entry, bytes: await writeZipEntry(r, at.get(entry), entry, dest, opts) }); } catch (e) { out.push({ entry, problem: e.message }); } }
    } finally { r.close(); }
    return out;
  }, async (r, limits) => {
    const { writeSync: write } = await import("node:fs");
    const results = wanted.map(({ entry }) => ({ entry, problem: `the archive has no entry ${entry}` }));
    const at = new Map();
    wanted.forEach(({ entry }, i) => { if (!at.has(entry)) at.set(entry, []); at.get(entry).push(i); });
    let open = [];
    try {
      await scanTarGz(r, (e) => {
        const mine = at.get(e.name);
        if (!mine) return null;
        at.delete(e.name);
        try { guardTarEntry(e, opts); open = mine.map((i) => ({ i, fd: openSync(wanted[i].dest, "w") })); } catch (err) { for (const i of mine) results[i] = { entry: e.name, problem: err.message }; return null; }
        return (part) => {
          if (part) { for (const o of open) write(o.fd, part); return; }
          for (const o of open) { closeSync(o.fd); results[o.i] = { entry: e.name, bytes: e.size }; }
          open = [];
        };
      }, { ...limits, stop: () => at.size === 0 });
    } finally { for (const o of open) { try { closeSync(o.fd); } catch { /* closed already */ } } }
    return results;
  });
}

// ---- mail (spec/13, ctx.mail) ----
const MAIL_ADDRESS = /^[A-Za-z0-9.!#$%&'*+/=?^_`{|}~-]{1,64}@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/;
const isMailAddress = (v) => typeof v === "string" && v.length <= 254 && MAIL_ADDRESS.test(v);
const MAIL_MAX = { recipients: 10, subject: 300, text: 50000 };
/** The addresses in a settings value (separated by commas, semicolons, spaces or lines), each once, and the first that is none. */
export function mailAddresses(value) {
  const list = [...new Set((typeof value === "string" ? value : "").split(/[ \t\r\n,;]+/).filter((x) => x !== ""))];
  return { list, wrong: list.find((x) => !isMailAddress(x)) ?? null, many: list.length > MAIL_MAX.recipients };
}

// implements entries are a name or { name, accepts }
// a region record (spec/13, region records; the same rules core's region storage keeps): an id core accepts, the
// fields a region has, a title, which region it goes in and who sees it. Returns what is wrong, or null.
const REGION_FIELDS = ["id", "title", "order", "metadata", "content"];
const REGION_KEY = /^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$/;
const REGION_VISIBILITIES = ["everywhere", "page", "pageAndChildren"];
export function regionRecordProblem(record) {
  if (!record || typeof record !== "object" || Array.isArray(record)) return "a record is an object";
  if (!REGION_KEY.test(String(record.id ?? ""))) return "the id is 1 to 128 letters, digits, dashes or underscores";
  const extra = Object.keys(record).find((k) => !REGION_FIELDS.includes(k));
  if (extra) return `"${extra}" is not a field of a region`;
  const title = typeof record.title === "string" ? Array.from(record.title).length : 0;
  if (title < 1 || title > 200) return "title is text of 1 to 200 characters";
  if (record.order !== undefined && !(Number.isInteger(record.order) && record.order >= 0)) return "order is a whole number from 0";
  const m = record.metadata;
  if (!m || typeof m !== "object" || Array.isArray(m)) return "metadata names the region";
  const name = typeof m.region === "string" ? Array.from(m.region).length : 0;
  if (name < 1 || name > 64) return "metadata.region is a region name of 1 to 64 characters";
  if (!REGION_VISIBILITIES.includes(m.visibility)) return `metadata.visibility is one of ${REGION_VISIBILITIES.join(", ")}`;
  if (m.visibility !== "everywhere" && typeof m.page !== "string") return "metadata.page names the page it shows on";
  if (record.content !== undefined && typeof record.content !== "string") return "content is text";
  return null;
}
const implEntry = (m, name) => (m.implements || []).map((e) => (typeof e === "string" ? { name: e } : e)).find((e) => e.name === name) || null;
const contractMethod = (name, op) => camelHook(name) + op[0].toUpperCase() + op.slice(1);
const SPEC_VERSION = SPEC_PACKAGE.version;
const USER_TOKEN_REQUIRED = "X-HAXCMS-User-Token header is required for this endpoint";
// Security: file extensions a server may run. ctx.files never writes or removes a name that carries one, in any
// position (shell.php, shell.php.jpg). The same list core's own uploads strip (haxcms-nodejs and haxcms-php
// HAXCMSFile).
const EXECUTABLE_FILE_EXTENSIONS = new Set(["php", "php3", "php4", "php5", "php7", "php8", "phtml", "phar", "phpt", "phps", "pht", "cgi", "pl", "py", "rb", "sh", "bash", "zsh", "ksh", "csh", "tcsh", "asp", "aspx", "jsp", "exe", "dll", "com", "bat", "cmd", "msi"]);
const TIERS = { "haxiam-core": 1, "haxiam-contrib": 2, "system-optional": 3, "system-core": 4, "system-contrib": 5, site: 6 };

const studly = (id) => id.split("-").map((p) => p[0].toUpperCase() + p.slice(1)).join("") + "Plugin";
// PHP method names (spec/13): camel case across both "." and "-", so a hook a dashed plugin defines
// (fx-definer.after.ping) still names a valid method (fxDefinerAfterPing)
function camelHook(name) { return name.split(/[.-]/).map((p, i) => (i ? p[0].toUpperCase() + p.slice(1) : p)).join(""); }
const getPath = (obj, path) => path.split(".").reduce((o, k) => (o == null ? undefined : o[k]), obj);
const cmpVersion = (a, b) => { const x = String(a).split(".").map(Number), y = String(b).split(".").map(Number); for (let i = 0; i < 3; i++) { if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) < (y[i] || 0) ? -1 : 1; } return 0; };
// what both backends write into a new site's site.json besides its id and title (their boilerplate/site/site.json).
// The reference site starts the same way, so a plugin that reads the license sees what it would on a real new site.
const NEW_SITE = { author: "", description: "", license: "by-sa" };
// what the assets route serves, by extension (spec/07): scripts, styles, images, fonts and data a page loads
export const ASSET_TYPES = Object.freeze({ ".js": "text/javascript", ".mjs": "text/javascript", ".css": "text/css", ".json": "application/json", ".svg": "image/svg+xml", ".png": "image/png", ".jpg": "image/jpeg", ".jpeg": "image/jpeg", ".gif": "image/gif", ".webp": "image/webp", ".avif": "image/avif", ".woff2": "font/woff2", ".woff": "font/woff", ".txt": "text/plain", ".map": "application/json" });
// anonymous calls to one operation from one client (spec/05): the default, and what x-hax-rate-limit may ask for
const RATE_DEFAULT = { requests: 60, per: "minute" };
const RATE_WINDOWS = { second: 1000, minute: 60000, hour: 3600000 };
const LIMITED_USER = ["id", "name", "displayName", "roles", "avatar"];
async function withTimeout(promise, ms, label) {
  let timer;
  try { return await Promise.race([promise, new Promise((_, rej) => { timer = setTimeout(() => rej(new Error(`${label} timed out after ${ms} ms`)), ms); })]); }
  finally { clearTimeout(timer); }
}

// store scopes that live with one site; the system engine (site: null) has none of them
const SITE_SCOPES = ["site", "siteData", "manifest"];

// What a backend answers when the registry (spec/03) refuses an enable or disable before the engine is asked. They
// live here, with the engine's own answers ("not installed", "required plugins cannot be disabled"), so every backend
// says the same thing and the message catalog has one place to cover.
export const REGISTRY_REFUSALS = Object.freeze({
  notInstalled: "not installed",
  blocked: "blocked by deployment config",
  locked: "locked by deployment config",
  systemEnabled: "enabled for the whole system; a site cannot turn it off",
  settingsScope: "these settings are not saved in this scope",
  // a system enable with everySite for a plugin whose manifest does not say everySite (spec/03, Every site)
  notEverySite: "this plugin is not turned on site by site",
  // an enable in a scope the manifest's enableScopes does not list (spec/03, Where a plugin can be turned on)
  wrongScope: "this plugin is not turned on in this scope",
  // a site enable of a plugin the deployment's sitePlugins list does not offer (spec/03, Plugins offered to sites)
  notOffered: "not offered to sites by this deployment",
  // an enable where the target lacks what the plugin cannot do without (spec/14)
  cannotRunHere: "this plugin cannot run here",
  // an operation or an enable that asks for a fresh sign-in check, from a caller who has not just given one (spec/05)
  reauthRequired: "A fresh sign-in check is required",
});

// A fresh sign-in check (spec/05): the scope of one of a plugin's actions, and what refuses a caller without it.
export const REAUTH_ENABLE = "enable";
export const reauthScope = (id, action) => `${id}.${action}`;
/** The scope turning this plugin on asks for, or null (spec/03). */
export function enableReauthOf(m) {
  const declared = m && m.reauthentication;
  return declared && typeof declared === "object" && declared[REAUTH_ENABLE] ? reauthScope(m.id, REAUTH_ENABLE) : null;
}
// what an operation that needs to know who is visiting answers when nobody is signed in (spec/05, Who is visiting)
const VISITOR_CAPABILITY = "visitors:identity";
const VISITOR_HEADERS = { "cache-control": "private, no-store" };
const signInRefusal = () => ({ status: 401, headers: { ...VISITOR_HEADERS }, body: { error: "unauthorized", code: "SIGN_IN_REQUIRED" } });
const reauthRefusal = (scope) => ({ status: 403, body: { error: REGISTRY_REFUSALS.reauthRequired, code: "REAUTH_REQUIRED", scope } });

// where a plugin can be turned on (spec/03): the manifest's enableScopes, both scopes when it says nothing
export function enableScopesOf(m) {
  return Array.isArray(m && m.enableScopes) && m.enableScopes.length ? [...m.enableScopes] : ["site", "system"];
}

// the deployment's sitePlugins enabled list (spec/03, Plugins offered to sites): a list is an allow list, a map works
// like the enabled themes (false is not offered, an id it does not name is), and null (no file) offers everything
export function offeredBySitePlugins(sitePlugins, id) {
  if (sitePlugins === null || sitePlugins === undefined) return true;
  const list = sitePlugins && typeof sitePlugins === "object" && !Array.isArray(sitePlugins) && "sitePlugins" in sitePlugins ? sitePlugins.sitePlugins : sitePlugins;
  if (Array.isArray(list)) return list.includes(id);
  if (list && typeof list === "object") return list[id] !== false;
  return true;
}

// what ctx.sites tells a plugin about a site and its pages (spec/13 section 4a): these fields and no others, so the
// rest of site.json (settings, git details, authors) stays with core. Times are ISO dates, null when not recorded.
const isoOf = (t) => {
  const n = typeof t === "string" && /^\d+$/.test(t) ? Number(t) : t;
  return Number.isInteger(n) && n > 0 && n < 1e11 ? new Date(n * 1000).toISOString() : null;
};
const textOr = (v, other = null) => (typeof v === "string" && v !== "" ? v : other);
export function siteSummary(s) {
  const m = s.site || {};
  const meta = (m.metadata && m.metadata.site) || {};
  return {
    name: s.name, id: textOr(m.id), title: textOr(m.title, s.name), path: textOr(s.path), url: textOr(s.url),
    domain: textOr(meta.domain), created: isoOf(meta.created), updated: isoOf(meta.updated),
    pageCount: Array.isArray(m.items) ? m.items.length : 0,
    remixedFrom: s.remixedFrom ? { title: textOr(s.remixedFrom.title), source: textOr(s.remixedFrom.source) } : null,
  };
}
export function sitePages(site) {
  const items = site && Array.isArray(site.items) ? site.items : [];
  return items.filter((i) => i && textOr(i.id)).map((i) => {
    const meta = i.metadata || {};
    return { id: i.id, title: textOr(i.title, i.id), slug: textOr(i.slug), parent: textOr(i.parent), order: Number.isFinite(Number(i.order)) ? Number(i.order) : 0, created: isoOf(meta.created), updated: isoOf(meta.updated), published: meta.published !== false };
  });
}

/**
 * Does a hook's value build on what an earlier plugin left, rather than replace it? Page content passes through every
 * plugin of a render stage in turn, each changing what it was given, and head and body are lists plugins add to: a
 * warning there would be one for every page view of a site that runs two such plugins.
 */
export function buildsOn(hook, key, before, after) {
  if (!hook.startsWith("render.")) return false;
  if (key === "content") return true;
  const keeps = (a, b) => {
    if (Array.isArray(a) && Array.isArray(b)) { const has = new Set(b.map((x) => JSON.stringify(x))); return a.every((x) => has.has(JSON.stringify(x))); }
    if (a && b && typeof a === "object" && typeof b === "object" && !Array.isArray(a) && !Array.isArray(b)) return Object.keys(a).every((k) => k in b && keeps(a[k], b[k]));
    return JSON.stringify(a) === JSON.stringify(b);
  };
  return keeps(before, after);
}

export class MemoryBackend {
  constructor({ haxcmsVersion = "26.10.1", runtime = "nodejs", site = { id: "00000000-0000-4000-8000-000000000001", name: "test-site", path: "/sites/test-site" }, user = { id: "u1", name: "admin", displayName: "Admin", roles: ["admin"], avatar: null, email: "admin@example.invalid", passwordHash: "never-exposed" }, hookTimeout = 5000, target = "server", knowsVisitors = false, hasUrl = null } = {}) {
    // where this backend runs (spec/14): a hosted server, the desktop app or the browser. It decides which plugins can
    // be active here and which run with a caveat
    if (!TARGETS.targets[target]) throw new Error(`unknown target "${target}"; known: ${Object.keys(TARGETS.targets).join(", ")}`);
    this.target = target;
    this.haxcms = { version: haxcmsVersion, runtime, target };
    // site: null is the system engine (spec/13 section 9): HAXcms-wide work with no site, for system-scope operations
    // and dashboard contributions; anything that needs a site refuses with requireSite()
    // a real, empty folder stands in for the site directory, so plugins that run commands there (git) can be tested
    if (site && (!site.path || site.path === "/sites/test-site")) site = { ...site, path: mkdtempSync(join(tmpdir(), "hax-site-")) };
    this.runtime = runtime;
    // uploads core saved to disk, by the handle input.files carries ({ name, upload }); ctx.archive reads them in place
    this.uploads = new Map();
    this.site = site;
    // fixed clock for byte-identical output across runtimes (ctx.now); a case may set run.now
    this.now = Date.parse("2026-01-01T00:00:00Z");
    this.user = user;
    // whether this site's visitors are people the deployment has signed in (ctx.site.knowsVisitors, spec/05)
    this.knowsVisitors = knowsVisitors === true;
    // whether ctx.site.url is an address the public can reach: true or false when a test says, else worked out by a host
    this.hasUrl = typeof hasUrl === "boolean" ? hasUrl : null;
    this.hookTimeout = hookTimeout;
    this.plugins = []; // in cascade order
    this.memory = new Map(); // store contents by key
    this.installed = new Set(); // "<plugin>:<scope>" that ran install
    this.entityParents = {}; // entity type -> parent type
    this.log = [];
    // core records plugins reach through ctx.entities: the site's site.json, pages, files
    this.revs = new Map(); // "type:id" -> revision, bumped on every write (optimistic concurrency for ctx.entities.save)
    this.managed = new Map(); // managed files written by plugins: path -> { plugin, content }
    this.shippedWarned = new Set(); // shipped records already warned about (spec/04, Shipped records)
    this.storeLocks = new Map(); // store key -> the tail of its queue of updates (ctx.storage.update)
    this.rate = new Map(); // "<operation>|<client>" -> { start, count } for anonymous calls (spec/05)
    this.execCalls = [];
    this.fetchCalls = [];
    // ctx.mail: whether this deployment can send (a case's run.mail), and what was handed over to be sent
    this.mailReady = false;
    this.mailSent = [];
    this.fetchFakes = {};
    this.execFakes = {};
    // the sites of this HAXcms, for ctx.sites (a case's run.sites)
    this.otherSites = [];
    this.records = { config: { core: { appStore: { apiKeys: {} } } }, site: site ? { [site.id]: { id: site.id, title: site.name, ...NEW_SITE, metadata: { plugins: {} }, items: [] } } : {}, page: {}, file: {} };
  }

  // the system engine has no site: site records, site stores, site files, rendering and rebuilds refuse there
  requireSite(what) {
    if (!this.site) throw new Error(`${what}: needs a site; this is the system engine`);
  }

  seed(records = {}) {
    if (records.site) this.requireSite("site records");
    if (records.site) this.records.site[this.site.id] = { id: this.site.id, ...NEW_SITE, metadata: { plugins: {} }, items: [], ...structuredClone(records.site) };
    for (const type of Object.keys(records)) if (type !== "site") for (const r of records[type]) { this.records[type] = this.records[type] || {}; this.records[type][r.id || r.uuid] = structuredClone(r); }
  }

  // ---- loading (spec/13 section 2) ----
  // dirs: paths, or { path, tier } objects. options: settings, stores (by plugin id), disabled, blocked, required.
  // `enabled`, when given, is the deployment's list of enabled plugin ids (the system registry, spec/03): a plugin that
  // is not on it, not required and not locked is `available` (installed, off) and none of its code is loaded. Left out,
  // every plugin found is enabled, which is what test cases over a handful of fixtures want.
  // `sitePlugins`, when given, is the deployment's sitePlugins enabled list (spec/03, Plugins offered to sites).
  async load(dirs, { settings = {}, stores = {}, enabled, disabled = [], blocked = [], required = [], records, sitePlugins = null, lacks = [] } = {}) {
    // what this engine was loaded with, so restart() can load a fresh engine the same way
    this.loadedWith = { dirs, options: { settings, enabled, disabled, blocked, required, sitePlugins } };
    this.sitePlugins = sitePlugins;
    if (records) this.seed(records);
    const found = [];
    for (const d of dirs) {
      const spec = typeof d === "string" ? { path: d, tier: "system-core" } : d;
      const dir = resolve(spec.path);
      let m;
      try { m = readAny(join(dir, "plugin.yaml")); } catch (e) { this.log.push({ level: "error", plugin: spec.path, message: `cannot read plugin.yaml: ${e.message}` }); continue; }
      found.push({ id: m && m.id, dir, manifest: m || {}, tier: spec.tier || "system-core", ops: {}, stores: {}, hookDefs: {}, entities: {}, settings: {}, explicit: new Set(), form: [], entry: null, status: "enabled", reason: null, unmet: [], needs: [], limited: [], targetUnmet: [] });
    }
    // higher tier wins a name collision
    found.sort((a, b) => TIERS[a.tier] - TIERS[b.tier]);
    const byId = new Map();
    for (const p of found) {
      if (byId.has(p.id)) this.log.push({ level: "warn", plugin: p.id, message: `${p.tier} copy (${p.manifest.version}) overrides ${byId.get(p.id).tier} copy (${byId.get(p.id).manifest.version})` });
      byId.set(p.id, p);
    }
    for (const p of byId.values()) {
      const m = p.manifest;
      const refuse = (reason) => { p.status = "refused"; p.reason = reason; this.log.push({ level: "error", plugin: p.id, message: reason }); };
      if (!validateManifest(m)) { refuse(`invalid manifest: ${validateManifest.errors.map((e) => `${e.instancePath || "/"} ${e.message}${e.params && e.params.additionalProperty ? ` (${e.params.additionalProperty})` : ""}`).join("; ")}`); }
      else if (cmpVersion(m.specVersion, SPEC_VERSION) > 0) refuse(`specVersion ${m.specVersion} is newer than this backend supports (${SPEC_VERSION})`);
      // code for another runtime only: refused here with the reason, rather than active with every operation
      // answering 501 and every hook silently skipped (spec/13 section 2)
      else if (m.kind !== "pack" && Array.isArray(m.runtimes) && !m.runtimes.includes(this.runtime)) refuse(`no ${this.runtime} implementation: this plugin ships ${m.runtimes.join(", ")} only`);
      else if (blocked.includes(p.id)) refuse("blocked by deployment config");
      else if (disabled.includes(p.id) && !m.required && !required.includes(p.id)) { p.status = "disabled"; p.reason = "disabled"; }
      else if (Array.isArray(enabled) && !enabled.includes(p.id) && !m.required && !required.includes(p.id)) { p.status = "available"; p.reason = "not enabled"; }
      if (p.status === "refused") { this.plugins.push(p); continue; }
      const api = m.openapi ? readAny(join(p.dir, m.openapi)) : null;
      // what it needs from a backend, and how this backend's target fits (spec/14)
      p.needs = backendNeeds(m, api);
      const fit = targetFit(m, p.needs, this.target);
      p.targetUnmet = fit.unmet;
      p.limited = fit.limited;
      // `lacks`: what this deployment does not have though its target provides it (spec/14): a HAXiam deployment has
      // no fresh sign-in check. Counted like a need the target itself lacks.
      for (const n of p.needs) {
        if (!lacks.includes(n) || !TARGETS.needs[n] || [...p.targetUnmet, ...p.limited].some((u) => u.key === `backend.${n}`)) continue;
        (TARGETS.needs[n].hard ? p.targetUnmet : p.limited).push({ key: `backend.${n}`, message: `Needs ${TARGETS.needs[n].title}, which this deployment does not have` });
      }
      // traces are for core and system plugins (spec/06, Traces): a site plugin that asks runs without one
      if (p.tier === "site" && (m.hooks || []).some((h) => h && h.trace === true)) p.limited = [...p.limited, { key: "hook.trace", message: "Traces are for core and system plugins; this site plugin gets no trace." }];
      if (api) {
        for (const [path, verbs] of Object.entries(api.paths || {})) for (const [verb, op] of Object.entries(verbs)) {
          if (!op || !op.operationId) continue;
          p.ops[op.operationId] = { operationId: op.operationId, path, verb, scope: op["x-hax-scope"] || api["x-hax-scope"] || "site", public: op["x-hax-public"] === true, atomic: (op["x-hax-transaction"] || api["x-hax-transaction"]) === "atomic", security: op.security || api.security || [], proxy: op["x-hax-proxy"] || null, rateLimit: op["x-hax-rate-limit"] || null, reauth: typeof op["x-hax-reauth"] === "string" && op["x-hax-reauth"] ? reauthScope(m.id, op["x-hax-reauth"]) : null, visitor: ["required", "optional"].includes(op["x-hax-visitor"]) ? op["x-hax-visitor"] : null };
        }
      }
      if (m.datastores) for (const s of readAny(join(p.dir, m.datastores)).stores) p.stores[s.id] = s;
      if (m.entities) { const e = readAny(join(p.dir, m.entities)); p.entities = e.entities || {}; p.entityMeta = e.metadata || {}; for (const [name, def] of Object.entries(p.entities)) if (def.extends) this.entityParents[name] = def.extends; }
      if (m.hookDefinitions) for (const h of readAny(join(p.dir, m.hookDefinitions))) p.hookDefs[h.name] = h;
      // defaults: config/settings.defaults.json next to the settings form (haxProperties fields carry no default)
      if (m.settings) { const dp = join(p.dir, dirname(m.settings), "settings.defaults.json"); if (existsSync(dp)) Object.assign(p.settings, readAny(dp)); }
      Object.assign(p.settings, settings[p.id] || {});
      p.explicit = new Set(Object.keys(settings[p.id] || {}));
      p.form = m.settings && existsSync(join(p.dir, m.settings)) ? readAny(join(p.dir, m.settings)).configure || [] : [];
      // where it appears in the workbench's Plugins area (spec/07 7.1a): config/admin.yaml's panel and screen, only those keys
      p.admin = adminOf(m.admin && existsSync(join(p.dir, m.admin)) ? readAny(join(p.dir, m.admin)) : null);
      p.storeOverrides = { ...(stores[p.id] || {}) };
      // code of a plugin that is not enabled is never loaded; enable() loads it then
      if (p.status !== "available") await this.loadEntry(p);
      this.plugins.push(p);
    }
    // dependencies: a missing or unusable dependency keeps the plugin disabled
    let changed = true;
    while (changed) {
      changed = false;
      for (const p of this.plugins) {
        if (p.status !== "enabled") continue;
        for (const dep of p.manifest.dependencies || []) {
          const d = this.get(dep.split("@")[0]);
          if (!d || d.status !== "enabled") { p.status = "disabled"; p.reason = `missing dependency ${dep}`; this.log.push({ level: "warn", plugin: p.id, message: p.reason }); changed = true; break; }
        }
      }
    }
    for (const p of this.plugins) if (p.status === "enabled") for (const c of p.manifest.conflicts || []) if (this.get(c) && this.get(c).status === "enabled") this.log.push({ level: "warn", plugin: p.id, message: `conflicts with ${c}; both are enabled` });
    // cascade order: dependencies before dependents, then required, then tier, then id
    const depth = (p, seen = new Set()) => (seen.has(p.id) ? 0 : 1 + Math.max(0, ...(p.manifest.dependencies || []).map((d) => this.get(d.split("@")[0])).filter(Boolean).map((d) => depth(d, new Set([...seen, p.id])))));
    this.plugins.sort((a, b) => depth(a) - depth(b) || (a.manifest.required ? 0 : 1) - (b.manifest.required ? 0 : 1) || TIERS[a.tier] - TIERS[b.tier] || a.id.localeCompare(b.id));
    for (const p of this.plugins) if (p.status === "enabled") await this.refreshStatus(p);
    // records of a plugin's own entities are read back from the store they declare (spec/04, Plugin entity storage)
    this.hydratePluginEntities();
    return this;
  }

  get(id) { return this.plugins.find((x) => x.id === id); }
  async loadEntry(p) {
    const m = p.manifest;
    if (p.entry || m.kind === "pack" || this.runtime !== "nodejs" || !m.entry || !m.entry.nodejs) return;
    try { const mod = await import(pathToFileURL(join(p.dir, m.entry.nodejs)).href); p.entry = mod.default || mod; }
    catch (e) { p.status = "failed"; p.reason = `entry failed to load: ${e.message}`; this.log.push({ level: "error", plugin: p.id, message: p.reason }); }
  }
  // One engine serves every request for its site, so who is asking cannot live on the engine: two requests in flight
  // would see each other's user. A backend calls forUser(user) per request and works through what it returns. The
  // view shares all engine state and has its own user, transaction and re-entry guard.
  forUser(user) {
    const root = this;
    const view = Object.create(this);
    Object.defineProperty(view, "user", { value: user, writable: true, enumerable: true });
    for (const k of ["now", "lastRuns", "fragments", "flushed", "collectingPrompts"]) {
      Object.defineProperty(view, k, { get: () => root[k], set: (v) => { root[k] = v; }, enumerable: true });
    }
    view.currentTx = null;
    view.running = null;
    return view;
  }
  // The plugin registry (spec/03): one entry per installed plugin with what the system needs to keep track of it.
  // Backends serve it at GET .../plugins; what is enabled is each plugin's record on the plugin entity (spec/03).
  registry() {
    return this.plugins.map((p) => {
      const m = p.manifest || {};
      const on = p.status === "active" || p.status === "inactive";
      return {
        id: p.id, title: m.title || p.id, description: m.description || null, version: m.version || null, tier: p.tier, kind: m.kind || "plugin",
        status: p.status, reason: p.reason, enabled: on, required: m.required === true,
        // the manifest's category, for grouping a list
        category: typeof m.category === "string" ? m.category : null,
        // a helper other plugins depend on (spec/03): a plugin list leaves it out, a confirmation names it
        hidden: m.hidden === true,
        unmet: p.unmet || [], limited: p.status === "refused" ? [] : p.limited || [],
        // what this backend's target cannot give it (spec/14): not empty means it cannot be turned on here
        unfit: p.status === "refused" ? [] : p.targetUnmet || [],
        needs: p.needs || [], targets: p.status === "refused" ? {} : targetSummary(m, p.needs || []),
        staticCapable: m.staticCapable === undefined ? !(p.needs || []).includes("backend") : m.staticCapable === true,
        dependencies: (m.dependencies || []).map((d) => d.split("@")[0]),
        // works better with these (spec/02): a screen offers them, never turns them on
        suggests: (m.suggests || []).map((d) => d.split("@")[0]),
        // the enable choices asked in this scope, and whether its work is per site (spec/03)
        enableOptions: (m.enableOptions || []).filter((f) => !f.scopes || f.scopes.includes(this.scopeName())).map(({ scopes, ...f }) => f),
        everySite: m.everySite === true,
        // where it can be turned on, and whether site owners are offered it (spec/03)
        enableScopes: enableScopesOf(m),
        offered: enableScopesOf(m).includes("site") && (p.tier === "site" || offeredBySitePlugins(this.sitePlugins, p.id)),
        // the fresh sign-in check turning it on asks for (spec/03), so a screen asks before it sends the enable
        enableReauth: enableReauthOf(m),
        // what the workbench offers under Configure (spec/07 7.1a): a settings form, and admin.yaml's panel and screen
        settingsForm: (p.form || []).length > 0,
        admin: p.admin || null,
        dependents: this.plugins.filter((x) => (x.status === "active" || x.status === "inactive") && (x.manifest.dependencies || []).some((d) => d.split("@")[0] === p.id)).map((x) => x.id),
      };
    });
  }
  // scheduled jobs (spec/13): the CLI or a timer plugin runs them; schedule.before.run may skip one
  async runSchedule(pluginId, jobId) {
    const p = this.get(pluginId);
    const job = p && (p.manifest.schedules || []).find((j) => j.id === jobId);
    if (!job) return { status: 404, body: { error: `no schedule ${jobId} in ${pluginId}` } };
    if (p.status !== "active") return { status: 409, body: { error: `${pluginId} is ${p.status}` } };
    const subject = { job: jobId, plugin: pluginId, scope: job.scope || "site", siteId: this.site ? this.site.id : null, lastRun: (this.lastRuns || {})[`${pluginId}:${jobId}`] ?? null };
    const before = await this.fire("schedule.before.run", subject);
    if (before.veto) return { status: 200, body: { ran: false, skipped: before.veto.message } };
    const started = this.now;
    let ok = true, error, value;
    try {
      const r = await this.transaction(async () => this.invoke(p, "schedule", job.handler, this.makeCtx(p, {}), []), { bulk: true, origin: `schedule:${pluginId}:${jobId}` });
      if (r.missing) throw new Error(`handler ${job.handler} is not implemented in ${this.runtime}`);
      value = r.value;
    } catch (e) { ok = false; error = e.message; this.log.push({ level: "error", plugin: pluginId, message: `schedule ${jobId}: ${e.message}` }); }
    this.lastRuns = { ...(this.lastRuns || {}), [`${pluginId}:${jobId}`]: this.now };
    await this.fire("schedule.after.run", { job: jobId, plugin: pluginId, scope: subject.scope, siteId: this.site ? this.site.id : null, ok, durationMs: this.now - started, ...(error ? { error } : {}) });
    return { status: ok ? 200 : 500, body: { ran: true, ok, ...(value != null ? { result: value } : {}), ...(error ? { error } : {}) } };
  }
  // metadata.plugins.<id> on core records (spec/04): only fields that plugin declared (entities.yaml metadata), with
  // the declared type; anything else is dropped with a warning. A plugin that is not installed keeps its data untouched.
  checkPluginMetadata(type, record) {
    const warnings = [];
    const bag = record && record.metadata && record.metadata.plugins;
    if (!bag || typeof bag !== "object") return warnings;
    const typeOk = (t, v) => (t === "any" ? true : t === "integer" ? Number.isInteger(v) : t === "array" ? Array.isArray(v) : t === "object" ? v && typeof v === "object" && !Array.isArray(v) : typeof v === t);
    for (const [pid, fields] of Object.entries(bag)) {
      const p = this.get(pid);
      if (!p || !fields || typeof fields !== "object") continue;
      const decl = { ...(((p.entityMeta || {})[type] || {}).fields || {}) };
      // a plugin's manifest stores live in site.json under the same namespace
      if (type === "site") for (const st of Object.values(p.stores)) if (st.scope === "manifest") decl[st.id] = { type: "any" };
      for (const [k, v] of Object.entries(fields)) {
        if (!decl[k]) { delete fields[k]; warnings.push({ message: `metadata.plugins.${pid}.${k} is not declared by ${pid} for ${type}; dropped`, severity: "warning", plugin: pid }); }
        else if (v !== null && !typeOk(decl[k].type, v)) { delete fields[k]; warnings.push({ message: `metadata.plugins.${pid}.${k} must be ${decl[k].type}; dropped`, severity: "warning", plugin: pid }); }
      }
    }
    for (const w of warnings) this.log.push({ level: "warn", plugin: w.plugin, message: w.message });
    return warnings;
  }
  // the unified contract (spec/05) as callers see it: every active plugin's operations mounted under its prefix;
  // x-hax-proxy is a server-side detail (upstream URL, key templates) and never leaves the server
  // plugin: only that plugin's operations, the document served at .../plugins/<id>/openapi.json (spec/13 section 5)
  unifiedContract({ scope, plugin } = {}) {
    const paths = {};
    for (const p of this.plugins.filter((x) => x.status === "active" && x.manifest.openapi && (!plugin || x.id === plugin))) {
      const api = readAny(join(p.dir, p.manifest.openapi));
      for (const [path, verbs] of Object.entries(api.paths || {})) for (const [verb, op] of Object.entries(verbs)) {
        if (!op || !op.operationId) continue;
        const sc = op["x-hax-scope"] || api["x-hax-scope"] || "site";
        if (scope && sc !== scope) continue;
        const { "x-hax-proxy": _hidden, ...pub } = op;
        const full = `${sc === "system" ? "/system/api" : "/x/api"}/v1/plugins/${p.id}${path}`;
        paths[full] = { ...(paths[full] || {}), [verb]: { ...pub, security: op.security || api.security || [], tags: [p.id] } };
      }
    }
    return { openapi: "3.1.0", info: { title: plugin ? `HAXcms plugin ${plugin}` : "HAXcms plugins", version: this.haxcms.version }, paths: Object.fromEntries(Object.entries(paths).sort(([a], [b]) => a.localeCompare(b))) };
  }
  // the merged theme registry: core's themes (a stand-in list here) and active plugins' registries/themes entries
  themeEntry(element) {
    const core = { "clean-one": { element: "clean-one", name: "Clean one", colorSchemes: ["light", "dark"] }, "clean-two": { element: "clean-two", name: "Clean two", colorSchemes: ["light"] } };
    for (const p of this.plugins.filter((x) => x.status === "active")) {
      const d = join(p.dir, "registries/themes");
      if (!existsSync(d)) continue;
      for (const f of readdirSync(d).filter((x) => /\.(json|ya?ml)$/.test(x))) { const t = readAny(join(d, f)); if (t.element === element) return { colorSchemes: ["light"], ...t, plugin: p.id }; }
    }
    return core[element] ? { ...core[element], plugin: null } : null;
  }
  // import.file (spec/06 contracts): the implementer for the file's extension converts; core turns HTML into pages
  async importFile(input) {
    let results;
    try { results = await this.callContract("import.file", "convert", input); } catch (e) { return { status: 400, body: { error: e.message } }; }
    const r = results[0];
    if (!r || !r.result) return { status: 500, body: { error: "the importer returned nothing" } };
    if (r.result.error) return { status: 422, body: { error: r.result.error, plugin: r.plugin } };
    const title = r.result.title || String(input.name || "import").replace(/\.[^.]+$/, "");
    const items = r.result.items || outlineFromHtml(r.result.html || "", { method: input.method || "site", type: input.type || "", parentId: input.parentId || null, titleValue: title });
    return { status: 200, body: { plugin: r.plugin, title, items, ...(r.result.files ? { files: r.result.files.map((f) => f.path) } : {}) } };
  }
  // core's own answer to import.file for the extensions the contract lists as `core` (Markdown): the same steps as the
  // backends' Markdown import (bytes as UTF-8, or Windows-1252 when they are not; BOM dropped; a leading front matter
  // title taken off; markdown-it 14 with html on, linkify off and footnotes). Core sanitizes page HTML when it saves, as
  // for every import. A host replaces this with its own core code (haxcms-nodejs src/lib/markdownImport.js,
  // haxcms-php MarkdownImport.php); markdown-it loads only when this runs, so a host that replaces it never loads it.
  async coreImportFile(input) {
    const bytes = Buffer.from(String((input && input.data) || ""), "base64");
    if (!bytes.length) return { error: "Uploaded file is empty" };
    if (bytes.includes(0)) return { error: "Uploaded file is not a valid text file." };
    let text;
    try { text = new TextDecoder("utf-8", { fatal: true }).decode(bytes); } catch { text = new TextDecoder("windows-1252").decode(bytes); }
    if (text.charCodeAt(0) === 0xfeff) text = text.slice(1);
    text = text.replace(/\r\n?/g, "\n");
    let title = "", body = text;
    const fm = /^---[ \t]*\n([\s\S]*?)\n(?:---|\.\.\.)[ \t]*(?:\n|$)/.exec(text);
    if (fm) {
      body = text.slice(fm[0].length);
      for (const line of fm[1].split("\n")) {
        if (!line.startsWith("title:") || line === "title:") continue;
        title = line.slice(6).replace(/^[ \t]+|[ \t]+$/g, "").replace(/^(["'])(.*)\1$/, "$2").trim();
        break;
      }
    }
    if (!coreMarkdown) {
      const [{ default: MarkdownIt }, { default: footnote }] = await Promise.all([import("markdown-it"), import("markdown-it-footnote")]);
      coreMarkdown = new MarkdownIt({ html: true, linkify: false }).use(footnote);
    }
    return { html: coreMarkdown.render(body), ...(title ? { title } : {}) };
  }
  // what an import screen (or any chooser) lists for a contract. opts.surface (admin, cli, mcp) keeps the implementers
  // offered there; a hidden plugin is never offered for a contract the caller chooses (spec/07, Choices)
  contractImplementers(name, opts = {}) {
    const chosen = ["chosen", "picked"].includes((CORE_CONTRACTS[name] || {}).dispatch);
    const out = [];
    for (const x of this.plugins) {
      const e = x.status === "active" && implEntry(x.manifest, name);
      if (!e || (chosen && x.manifest.hidden === true)) continue;
      if (opts && opts.surface && !(e.surfaces || ["admin", "cli", "mcp"]).includes(opts.surface)) continue;
      const row = { id: x.id, title: x.manifest.title, description: x.manifest.description };
      for (const k of ["accepts", "provides", "input", "uploads", "surfaces"]) if (e[k]) row[k] = e[k];
      out.push(row);
    }
    return out;
  }
  // choices (spec/07): for every core contract the caller chooses one implementer for, what one surface offers
  contractChoices(surface) {
    const out = {};
    for (const [name, def] of Object.entries(CORE_CONTRACTS)) {
      if (def.dispatch !== "chosen") continue;
      const impl = this.contractImplementers(name, { surface }).map(({ surfaces, ...rest }) => (void surfaces, rest));
      if (impl.length) out[name] = impl;
    }
    return out;
  }
  // what the front end is told (spec/07, Front-end extension points): contract name -> the named results active
  // implementers provide; plugin titles only for display, so core screens key on contract and result names
  advertisedContracts() {
    const out = {};
    for (const [name, def] of Object.entries(CORE_CONTRACTS)) {
      if (!def.advertise) continue;
      const impl = this.contractImplementers(name);
      if (!impl.length) continue;
      out[name] = { provides: [...new Set(impl.flatMap((x) => x.provides || []))].sort(), providers: impl.map((x) => ({ title: x.title, provides: x.provides || [] })) };
    }
    return out;
  }
  isListed(pg) {
    const m = pg.metadata || {};
    const no = (v) => v === false || v === 0 || ["false", "0", "no", "off"].includes(String(v).toLowerCase());
    const yes = (v) => v === true || v === 1 || ["true", "1", "yes", "on"].includes(String(v).toLowerCase());
    return !("published" in m && no(m.published)) && !("hideInMenu" in m && yes(m.hideInMenu)) && !(this.fragments || []).includes(pg.id);
  }
  listRecords(type, query = {}) {
    const { listed, ...rest } = query;
    return Object.values(this.recordsOf(type)).filter((r) => (listed === undefined || (type === "page" && this.isListed(r) === listed)) && Object.entries(rest).every(([k, v]) => r[k] === v));
  }
  // ---- shipped records (spec/04): registries/records/<entity>/*.yaml, records of another plugin's entity ----
  // the plugin that defines an entity type and lets others ship records of it, or null
  shippableBy(type) {
    return this.plugins.find((p) => p.status !== "refused" && p.entities && p.entities[type] && p.entities[type].shippable === true) || null;
  }
  shipWarn(p, message) {
    const key = `${p.id}|${message}`;
    if (this.shippedWarned.has(key)) return;
    this.shippedWarned.add(key);
    this.log.push({ level: "warn", plugin: p.id, message });
  }
  // the records one installed plugin ships for a type: only for an entity it defines, depends on or suggests. Reads
  // its registry files; loads none of its code.
  shippedFiles(p, type) {
    const definer = this.shippableBy(type);
    if (!definer || p.status === "refused") return [];
    const related = [...(p.manifest.dependencies || []), ...(p.manifest.suggests || [])].map((d) => d.split("@")[0]);
    if (p !== definer && !related.includes(definer.id)) return [];
    const cache = p.shippedCache || (p.shippedCache = new Map());
    if (cache.has(type)) return cache.get(type);
    const dir = join(p.dir, "registries/records", type);
    const out = [];
    for (const f of existsSync(dir) ? readdirSync(dir).filter((x) => /\.(ya?ml|json)$/.test(x)).sort() : []) {
      let r = null;
      try { r = readAny(join(dir, f)); } catch { /* reported below */ }
      const missing = r && typeof r === "object" ? (definer.entities[type].requiredFields || []).filter((k) => r[k] === undefined || r[k] === null || r[k] === "") : [];
      if (!r || typeof r !== "object" || Array.isArray(r) || !RECORD_UUID.test(String(r.uuid))) this.shipWarn(p, `registries/records/${type}/${f}: not a record with a uuid; left out`);
      else if (missing.length) this.shipWarn(p, `registries/records/${type}/${f}: missing ${missing.join(", ")}; left out`);
      else out.push({ ...r, shipped: { plugin: p.id, title: p.manifest.title || p.id } });
    }
    cache.set(type, out);
    return out;
  }
  // what active plugins ship for a type now, by uuid. A stored record with the same uuid is the site's own and wins.
  shippedRecords(type) {
    const out = {};
    const definer = this.shippableBy(type);
    if (!definer || definer.status !== "active") return out;
    const stored = this.records[type] || {};
    for (const p of this.plugins) {
      if (p.status !== "active") continue;
      for (const r of this.shippedFiles(p, type)) {
        if (Object.hasOwn(stored, r.uuid)) this.shipWarn(p, `${type} ${r.uuid}: a stored record has this uuid and is used instead`);
        else if (Object.hasOwn(out, r.uuid)) this.shipWarn(p, `${type} ${r.uuid}: already shipped by ${out[r.uuid].shipped.plugin}; left out`);
        else out[r.uuid] = r;
      }
    }
    return out;
  }
  // stored and shipped records of a type, by key; core's own types are never shipped and are answered as they are held
  recordsOf(type) {
    const stored = this.records[type] || {};
    return this.shippableBy(type) ? { ...stored, ...this.shippedRecords(type) } : stored;
  }
  recordOf(type, id) { return (this.records[type] || {})[id] || this.shippedRecords(type)[id] || null; }
  // which installed plugin ships a record, on or off, so an editor can be told what to turn back on
  shippedBy(type, id) {
    for (const p of this.plugins) if (this.shippedFiles(p, type).some((r) => r.uuid === id)) return { plugin: p.id, title: p.manifest.title || p.id, status: p.status };
    return null;
  }
  /**
   * What active plugins say a view can use of their entities (spec/04, What a view can use), in load order. An entity
   * is private unless its records are in the site's public folder and it holds no personal data, whatever it says.
   */
  entityViews() {
    const out = [];
    for (const p of this.plugins) {
      if (p.status !== "active") continue;
      for (const [type, def] of Object.entries(p.entities || {})) {
        if (!def.views || !def.views.fields) continue;
        const store = p.stores[def.store];
        const open = !!store && ["site", "manifest"].includes(store.scope) && store.personalData !== true && def.personalData !== true && def.views.private !== true;
        const fields = Object.entries(def.views.fields).map(([name, f]) => ({ name, title: f.title, type: f.type, from: f.from || name, ...(f.show === false ? { show: false } : {}), ...(f.private === true ? { private: true } : {}) }));
        out.push({ type, plugin: { id: p.id, title: p.manifest.title || p.id }, primaryKey: def.primaryKey || "uuid", title: def.views.title, private: !open, fields });
      }
    }
    return out;
  }
  /**
   * The fields active plugins keep on a core record (`metadata.<type>.fields`) that say what a view can use of them
   * (spec/04, What a view can use), in load order. Each is named after its plugin, so two never clash.
   */
  entityViewFields(type) {
    const out = [];
    for (const p of this.plugins) {
      if (p.status !== "active") continue;
      for (const [field, def] of Object.entries(((p.entityMeta || {})[type] || {}).fields || {})) {
        if (!def.view) continue;
        const name = `${p.id}-${field}`.replace(/-([A-Za-z0-9])/g, (_, c) => c.toUpperCase());
        out.push({ name, title: def.view.title, type: def.view.type, plugin: { id: p.id, title: p.manifest.title || p.id }, field, private: def.view.private === true });
      }
    }
    return out;
  }
  shippedVeto(type, id) {
    const r = this.shippedRecords(type)[id];
    return r ? { status: 409, message: `${type} ${id} comes with ${r.shipped.title} and is read-only; make a copy to change it` } : null;
  }
  siteInfo() {
    if (!this.site) return null;
    const rec = (this.records.site || {})[this.site.id] || {};
    const domain = rec.metadata && rec.metadata.site && rec.metadata.site.domain;
    const url = String(domain || `https://haxcms.example.invalid/sites/${this.site.name}/`).replace(/\/?$/, "/");
    // the stand-in address above is for tests; a host that has no address to give says so (spec/13, site)
    return { ...this.site, url, hasUrl: this.hasUrl !== false, knowsVisitors: this.knowsVisitors === true };
  }
  elements(p) {
    const d = join(p.dir, "registries/elements");
    return existsSync(d) ? readdirSync(d).filter((f) => /\.(ya?ml|json)$/.test(f)).sort().map((f) => readAny(join(d, f))) : [];
  }
  // legacy.settings (spec/02): a plugin setting still living at its old core location. `config:a.b` is the core
  // config; anything else is a path in the site's site.json.
  legacyLocation(path) {
    if (path.startsWith("config:")) return { type: "config", id: "core", keys: path.slice(7).split(".") };
    return { type: "site", id: this.site.id, keys: path.split(".") };
  }
  legacyValue(path) {
    if (!this.site && !path.startsWith("config:")) return undefined;
    const { type, id, keys } = this.legacyLocation(path);
    return keys.reduce((o, k) => (o == null ? undefined : o[k]), (this.records[type] || {})[id]);
  }
  // reads fall back to the old location until the move on first install has run
  // (a default does not count as a value; only one someone saved does)
  effectiveSettings(p) {
    const out = { ...p.settings };
    for (const [key, path] of Object.entries((p.manifest.legacy || {}).settings || {})) {
      if (p.explicit.has(key)) continue;
      const v = this.legacyValue(path);
      if (v !== undefined && v !== null && v !== "") out[key] = this.coerceSetting(p, key, v);
    }
    return out;
  }
  // old values were often strings ("1", "true"); they take the type of the settings form field they move into
  coerceSetting(p, key, v) {
    const f = p.form.find((x) => x.property === key);
    if (!f) return v;
    if (f.inputMethod === "boolean") return v === true || v === 1 || ["1", "true", "yes", "on"].includes(String(v).toLowerCase());
    if (f.inputMethod === "number") return Number(v);
    return v;
  }
  // first install: core moves each legacy setting into the plugin's settings and removes the old copy, through the
  // normal config and entity hooks, so a plugin needs no install code for it
  async moveLegacySettings(p) {
    const moved = {};
    for (const [key, path] of Object.entries((p.manifest.legacy || {}).settings || {})) {
      const v = this.legacyValue(path);
      if (v === undefined || v === null || v === "") continue;
      if (!p.explicit.has(key)) moved[key] = this.coerceSetting(p, key, v);
      const { type, id, keys } = this.legacyLocation(path);
      const rec = structuredClone(this.records[type][id]);
      // remove the key, then any parent it leaves empty
      const chain = [rec];
      for (const k of keys.slice(0, -1)) chain.push(chain[chain.length - 1][k]);
      delete chain[chain.length - 1][keys[keys.length - 1]];
      for (let i = chain.length - 1; i > 0; i--) if (chain[i] && typeof chain[i] === "object" && !Object.keys(chain[i]).length) delete chain[i - 1][keys[i - 1]]; else break;
      await this.saveEntity(type, rec);
    }
    if (Object.keys(moved).length) {
      const r = await this.saveConfig(p.id, moved);
      if (r.status !== 200) throw new Error(`moving legacy settings failed: ${r.body.error}`);
      this.log.push({ level: "info", plugin: p.id, message: `moved ${Object.keys(moved).join(", ")} from the core location into plugin settings` });
    }
  }
  // ctx.fetch: egress is checked on every hop, the call recorded, and fetchOnce answers each hop (the case's
  // `fetch` fakes here; a host's network); without a fake the network is simply off
  // call: the contract call this fetch belongs to ({ inputHost }), when there is one. The host an { input: url }
  // egress entry opens is that call's own, never kept on the plugin, so two calls running at once (two people
  // importing from different addresses) each reach their own host and neither closes the other's.
  async fetchFor(p, url, init = {}, call = null) {
    // redirects are followed (up to 5), and every hop is checked again: egress list, then the SSRF guard (spec/13)
    let current = String(url);
    for (let hop = 0; hop < 6; hop++) {
      const host = new URL(current).hostname;
      const hosts = this.egressHosts(p, call);
      if (/^(localhost|127\.|10\.|192\.168\.|169\.254\.|0\.|\[?::1\]?$)/.test(host) || /^172\.(1[6-9]|2\d|3[01])\./.test(host) || host.endsWith(".internal") || host.endsWith(".local")) throw new Error(`fetch to ${host} not allowed (private address)`);
      if (!(p.manifest.capabilities || []).includes("network:egress") || !(hosts.includes("*") || hosts.includes(host))) throw new Error(`fetch to ${host} not allowed${hop ? " (redirected)" : ""}`);
      this.secretGuard(p, host, current, init, hop, call);
      // header names are recorded so cases can see where a key travelled; values never are
      this.fetchCalls.push({ plugin: p.id, method: (init.method || "GET").toUpperCase(), url: current, headers: Object.keys(headerMap(init.headers)).sort() });
      const res = await this.fetchOnce(p, current, init, host);
      const location = res.headers && res.headers.get ? res.headers.get("location") : null;
      if ([301, 302, 303, 307, 308].includes(res.status) && location) { current = new URL(location, current).toString(); continue; }
      res.url = current;
      return res;
    }
    throw new Error("too many redirects");
  }

  // one hop, no redirect followed (fetchFor checks the next hop itself). Here the answer comes from the case's fakes,
  // matched by exact URL, then the URL without its query, then the host; a host overrides this to go to the network.
  async fetchOnce(p, url, init, host) {
    const fakes = this.fetchFakes || {};
    const fake = fakes[url] || fakes[url.split("?")[0]] || fakes[host];
    if (!fake) throw new Error("network is disabled in the harness");
    const status = fake.status ?? 200;
    const headers = Object.fromEntries(Object.entries(fake.headers || {}).map(([k, v]) => [k.toLowerCase(), v]));
    const body = typeof fake.body === "string" ? fake.body : JSON.stringify(fake.body ?? null);
    return { status, ok: status < 400, url, headers: new Map(Object.entries(headers)), text: async () => body, json: async () => JSON.parse(body) };
  }

  // egress: fixed hosts, plus hosts of the URLs in any setting named by { setting } (spec/08)
  // the call a ctx belongs to (see fetchFor); null for a ctx this engine did not make
  callOf(ctx) {
    return (this.ctxCalls && this.ctxCalls.get(ctx)) || null;
  }
  egressHosts(p, call = null) {
    return this.hostsFrom(p, p.manifest.egress || [], call);
  }
  // hosts named by a list of egress-shaped entries (egress itself, or a secret field's x-secret-egress)
  hostsFrom(p, entries, call = null) {
    const eff = this.effectiveSettings(p);
    return entries.flatMap((e) => (typeof e === "string" ? [e] : e.any ? ["*"] : e.input ? (call && call.inputHost ? [call.inputHost] : []) : String(eff[e.setting] || "").split("\n").map((u) => { try { return new URL(u.trim()).hostname; } catch { return null; } }).filter(Boolean)));
  }
  // x-secret-egress (spec/07): a secret setting's value may only travel (URL, header or body; plain, URL-encoded or
  // base64) to the hosts its field names. A secret field without x-secret-egress may go to any egress host.
  secretGuard(p, host, url, init, hop, call = null) {
    const eff = this.effectiveSettings(p);
    const carriers = [String(url), ...Object.values(headerMap(init.headers)).map(String), typeof init.body === "string" ? init.body : ""];
    for (const f of p.form) {
      if (!f["x-secret"] || !Array.isArray(f["x-secret-egress"])) continue;
      const v = eff[f.property];
      if (typeof v !== "string" || v.length < 4) continue;
      const forms = [v, encodeURIComponent(v), Buffer.from(v).toString("base64")];
      if (!carriers.some((c) => forms.some((x) => c.includes(x)))) continue;
      const allowed = this.hostsFrom(p, f["x-secret-egress"], call);
      if (!(allowed.includes("*") || allowed.includes(host))) throw new Error(`secret setting "${f.property}" may not be sent to ${host}${hop ? " (redirected)" : ""}`);
    }
  }
  // x-hax-proxy (spec/05): a GET operation answered by core from the declaration, with no plugin code. Templates may
  // read settings ({{settings.apiKey}}) and only the listed query parameters pass through from the caller.
  async proxy(p, op, req) {
    const d = op.proxy;
    const fill = (v) => String(v).replace(/\{\{settings\.(\w+)\}\}/g, (m, k) => String(this.effectiveSettings(p)[k] ?? ""));
    const u = new URL(fill(d.url));
    for (const [k, v] of Object.entries(d.query || {})) u.searchParams.set(k, fill(v));
    for (const k of d.pass || []) if (req.query[k] !== undefined) u.searchParams.set(k, String(req.query[k]));
    try {
      const res = await this.fetchFor(p, u.toString());
      const text = await res.text();
      let body; try { body = JSON.parse(text); } catch { body = text; }
      return { status: res.status, body };
    } catch (e) {
      this.log.push({ level: "warn", plugin: p.id, message: `${op.operationId || "proxy"}: ${e.message}` });
      return { status: 502, body: { error: `${u.hostname} could not be reached` } };
    }
  }
  // ctx.exec in the harness: checks the exec list, records the call (file names only, never their content) and
  // answers from the case's `exec` fakes; nothing runs
  async execFor(p, cmd, args, opts = {}) {
    if (!(p.manifest.capabilities || []).includes("exec:run") || !(p.manifest.exec || []).includes(cmd)) throw new Error(`${p.id} may not run "${cmd}" (not in its exec list)`);
    if (!Array.isArray(args) || args.some((a) => typeof a !== "string")) throw new Error("exec args must be a list of strings (no shell)");
    const call = { plugin: p.id, cmd, args: args.map((a) => a.replace(/\{tmp\}/g, "<tmp>")), files: Object.keys(opts.files || {}).sort() };
    this.execCalls.push(call);
    return this.execOnce(p, cmd, args, opts);
  }
  // runs one checked command. Here the answer comes from the case's exec fakes; a host overrides this to run the
  // command for real (no shell, a private {tmp} folder for files, a timeout).
  async execOnce(p, cmd, args, opts = {}) {
    const fake = (this.execFakes || {})[cmd];
    if (!fake) throw new Error(`exec "${cmd}" has no fake in this case (run.exec)`);
    return { code: fake.code ?? 0, stdout: fake.stdout ?? "", stderr: fake.stderr ?? "" };
  }
  // privacy.consentSetting: requiresConsent counts only where that boolean setting is on (spec/05)
  effectivePrivacy(p) {
    const pr = p.manifest.privacy; if (!pr) return null;
    if (!pr.consentSetting || p.settings[pr.consentSetting] === true) return pr;
    return { ...pr, requiresConsent: [] };
  }
  status() { return this.plugins.map((p) => ({ id: p.id, status: p.status, reason: p.reason, unmet: p.unmet, limited: p.status === "active" ? p.limited || [] : [] })); }
  active(id) { const p = this.get(id); return !!p && p.status === "active"; }
  hookContract(name) { return CORE_HOOKS.find((c) => c.name === name) || this.plugins.map((p) => p.hookDefs[name]).find(Boolean); }

  // a required settings field without a value is an unmet requirement on its own (spec/03); hooks add the rest
  requiredUnmet(p) {
    const eff = this.effectiveSettings(p);
    // what this backend's target cannot give the plugin comes first (spec/14): no setting fixes that
    return [...(p.targetUnmet || []), ...p.form.filter((f) => f.required && (eff[f.property] === undefined || eff[f.property] === null || eff[f.property] === "")).map((f) => ({ key: `settings.${f.property}`, message: `Set ${f.title || f.property}` }))];
  }
  async refreshStatus(p) {
    const before = await this.fire("plugin.before.requirements", this.requiredUnmet(p), { only: p.id, includeInactive: true });
    p.unmet = before.subject || [];
    const prev = p.status;
    p.status = p.unmet.length ? "inactive" : "active";
    await this.fire("plugin.after.requirements", { id: p.id, scope: "system", status: p.status, unmet: p.unmet }, { only: p.id, includeInactive: true, previous: prev });
  }

  // ---- enable / disable (spec/03) ----
  // where this engine runs: one site's engine, or the system's (spec/06, Scopes)
  scopeName() { return this.site ? "site" : "system"; }
  // the subject of plugin.* lifecycle hooks: which plugin, where, and the enable choices it was given
  lifecycleSubject(p, options) {
    return { id: p.id, version: p.manifest.version, scope: this.scopeName(), ...(this.site ? { siteId: this.site.id } : {}), ...(options ? { options } : {}) };
  }
  // the enable choices a plugin declares for this scope (spec/03, Enable choices): fields of the settings-form kind,
  // asked once when it is turned on, passed to its install and enable hooks and kept on its record. Unknown keys and
  // values of the wrong kind are refused; a choice left out takes its default.
  enableChoices(p, given) {
    const fields = (p.manifest.enableOptions || []).filter((f) => !f.scopes || f.scopes.includes(this.scopeName()));
    if (!fields.length) return given && Object.keys(given).length ? { error: "this plugin has no enable choices here" } : { options: null };
    const values = given && typeof given === "object" && !Array.isArray(given) ? given : {};
    for (const k of Object.keys(values)) if (!fields.some((f) => f.property === k)) return { error: `unknown enable choice: ${k}` };
    const options = {};
    for (const f of fields) {
      const v = Object.prototype.hasOwnProperty.call(values, f.property) ? values[f.property] : f.default;
      if (v === undefined) continue;
      const ok = f.inputMethod === "boolean" ? typeof v === "boolean" : f.inputMethod === "select" ? Object.prototype.hasOwnProperty.call(f.options || {}, String(v)) : typeof v === "string" && v.length <= 1000;
      if (!ok) return { error: `enable choice ${f.property} has the wrong kind of value` };
      options[f.property] = v;
    }
    return { options };
  }
  async enable(id, opts = {}) {
    const p = this.get(id);
    if (!p) return { status: 404, body: { error: "not installed" } };
    if (p.status === "refused") return { status: 409, body: { error: p.reason } };
    // only where the manifest says it can be turned on, and on a site only when the deployment offers it (spec/03);
    // refused before any hook runs
    if (!enableScopesOf(p.manifest).includes(this.scopeName())) return { status: 409, body: { error: REGISTRY_REFUSALS.wrongScope, enableScopes: enableScopesOf(p.manifest) } };
    // a site's own copy (tier site) is the site's, not something the deployment offers
    if (this.site && p.tier !== "site" && !offeredBySitePlugins(this.sitePlugins, id)) return { status: 409, body: { error: REGISTRY_REFUSALS.notOffered } };
    // it could never do its job on this target (spec/14), so it is not turned on; one already on (a site that moved
    // here) stays on, inactive, and can be turned off
    if ((p.targetUnmet || []).length) return { status: 409, body: { error: `${REGISTRY_REFUSALS.cannotRunHere}: ${p.targetUnmet.map((u) => u.message).join("; ")}`, unmet: p.targetUnmet } };
    // Security: a plugin whose manifest says reauthentication.enable is turned on only by a caller who has just passed
    // the fresh sign-in check for <id>.enable (spec/03); a Kit, an import or a script carries none, so it stays off
    const enableScope = enableReauthOf(p.manifest);
    if (enableScope && opts.reauth !== enableScope) return reauthRefusal(enableScope);
    const choices = this.enableChoices(p, opts.options);
    if (choices.error) return { status: 400, body: { error: choices.error } };
    const subject = this.lifecycleSubject(p, choices.options);
    const wasStatus = p.status;
    await this.loadEntry(p);
    if (p.status === "failed" && !p.entry && p.reason && p.reason.startsWith("entry failed")) return { status: 409, body: { error: p.reason, status: "failed", previous: wasStatus } };
    // a dependency that is off keeps it off; the caller enables the dependency first (after confirmation, spec/03)
    const missing = (p.manifest.dependencies || []).map((d) => d.split("@")[0]).filter((d) => { const x = this.get(d); return !x || !(x.status === "active" || x.status === "inactive"); });
    if (missing.length) return { status: 409, body: { error: "enable its dependencies first", dependencies: missing } };
    p.reason = null;
    p.status = "active"; // hooks of the plugin itself run during its own enable
    try {
      const installKey = `${id}:${this.site ? this.site.id : "system"}`;
      const first = !this.installed.has(installKey);
      for (const name of [...(first ? ["plugin.before.install"] : []), "plugin.before.enable"]) {
        const r = await this.fire(name, subject, { strict: true });
        if (r.veto) throw new Error(r.veto.message);
      }
      if (first) { this.installed.add(installKey); await this.moveLegacySettings(p); await this.fire("plugin.after.install", subject, { strict: true }); }
      await this.fire("plugin.after.enable", subject, { strict: true });
      await this.refreshStatus(p);
      return { status: 200, body: { id, status: p.status, ...(choices.options ? { options: choices.options } : {}) } };
    } catch (e) {
      p.status = "failed"; p.reason = e.message;
      this.log.push({ level: "error", plugin: id, message: `enable failed: ${e.message}` });
      return { status: 409, body: { error: e.message, status: "failed", previous: wasStatus } };
    }
  }

  // opts.options: the choices it was enabled with (its record keeps them), so its disable hooks can undo what they set up
  async disable(id, opts = {}) {
    const p = this.get(id);
    if (!p) return { status: 404, body: { error: "not installed" } };
    if (p.manifest.required) return { status: 409, body: { error: "required plugins cannot be disabled" } };
    const dependents = this.plugins.filter((x) => (x.status === "active" || x.status === "inactive") && (x.manifest.dependencies || []).some((d) => d.split("@")[0] === id)).map((x) => x.id);
    if (dependents.length) return { status: 409, body: { error: "other plugins depend on it", dependents } };
    const subject = this.lifecycleSubject(p, opts.options || null);
    const r = await this.fire("plugin.before.disable", subject);
    if (r.veto) return { status: r.veto.status || 409, body: { error: r.veto.message } };
    await this.fire("plugin.after.disable", subject);
    p.status = "disabled"; p.reason = "disabled";
    // blocks already placed keep rendering (the registry keeps every element); authors just can no longer insert or
    // edit them, so the owner is told where they are (spec/07)
    const tags = this.elements(p).filter((e) => e.role === "block").map((e) => e.tag);
    const inUse = Object.values(this.records.page || {}).map((pg) => ({ page: pg.id, tags: tags.filter((t) => new RegExp(`<${t}[\\s>/]`).test(pg.content || "")) })).filter((x) => x.tags.length);
    return { status: 200, body: { id, status: "disabled", ...(inUse.length ? { inUse } : {}) } };
  }

  // ---- settings (spec/13 section 7) ----
  // where a backend writes a plugin's saved settings (its record, and any secrets); the reference keeps them in memory
  // and names the file. Called between config.before.save and config.after.save.
  // ---- ctx.mail (spec/13): core sends; a plugin says what, and which of its settings holds the addresses ----
  /** Whether mail can go out here at all. A host answers for its own mail service. */
  mailIsReady() { return this.mailReady === true; }
  /** This site's address on the install that sends (never the request's), with a trailing slash. A host answers. */
  mailBase() { return `https://haxcms.example.invalid/${this.site ? `sites/${this.site.name}/` : ""}`; }
  /** One message handed over: { plugin, to, subject, text, replyTo, language? }; no language is English. It is sent after the response, never during it. */
  deliverMail(message) { this.mailSent.push(message); }
  mailAvailableTo(p) { return (p.manifest.capabilities || []).includes("mail:send") && this.mailIsReady(); }
  mailLinkFor(p, path) {
    if (!this.mailAvailableTo(p)) return "";
    const rest = String(path ?? "").replace(/^\/+/, "");
    return this.mailBase() + (/^[A-Za-z0-9/_-]*$/.test(rest) ? rest : "");
  }
  /** The suffix of a language's files in registries/locales, "" for English and anything unknown. A host asks its registry. */
  localeCode(lang) {
    const code = String(lang || "").split(/[-_]/)[0].toLowerCase();
    return code !== "en" && /^[a-z]{2,3}$/.test(code) ? code : "";
  }
  /** What this plugin's mail says in the site's language: { language, words: { key: text } }; English when it has no such words. */
  mailWords(p) {
    const code = this.localeCode(this.site && getPath(this.records.site[this.site.id], "metadata.site.settings.lang"));
    const file = code && ["json", "yaml", "yml"].map((ext) => join(p.dir, "registries/locales", `${code}.${ext}`)).find((f) => existsSync(f));
    const words = Object.fromEntries(Object.entries((file && readAny(file)) || {}).filter(([k, v]) => k.startsWith("mail.") && typeof v === "string" && v !== "").map(([k, v]) => [k.slice(5), v]));
    return { language: Object.keys(words).length ? code : "en", words };
  }
  /** One of the manifest's mailText in the site's language, its {names} filled in. */
  mailTextFor(p, key, values) {
    const english = p.manifest.mailText || {};
    if (!Object.hasOwn(english, key)) throw new Error(`${p.id} has no mailText "${key}"`);
    const { words } = this.mailWords(p);
    const given = values && typeof values === "object" ? values : {};
    return (Object.hasOwn(words, key) ? words[key] : english[key]).replace(/\{(\w+)\}/g, (all, name) => (Object.hasOwn(given, name) && ["string", "number"].includes(typeof given[name]) ? String(given[name]) : all));
  }
  /**
   * Security: recipients are named by a setting an admin saved (a field with x-mail-recipients), never given as
   * addresses, so nothing a visitor sends can choose where the install's mail goes. From belongs to the install.
   * Answers { queued } and, when nothing was, a reason: off | recipient | refused.
   */
  sendMailFor(p, message) {
    if (!(p.manifest.capabilities || []).includes("mail:send")) throw new Error(`${p.id} needs the mail:send capability to send mail`);
    const m = message && typeof message === "object" ? message : {};
    const setting = m.to && typeof m.to === "object" ? m.to.setting : undefined;
    if (!p.form.some((f) => f.property === setting && f["x-mail-recipients"] === true)) throw new Error(`${p.id}: mail goes to { setting }, a settings field with x-mail-recipients`);
    if (!this.mailIsReady()) return { queued: 0, reason: "off" };
    const { list, wrong, many } = mailAddresses(this.effectiveSettings(p)[setting]);
    if (!list.length || wrong !== null || many) return { queued: 0, reason: "recipient" };
    const subject = typeof m.subject === "string" ? m.subject : "";
    const text = typeof m.text === "string" ? m.text.replace(/\r\n?/g, "\n") : "";
    const replyTo = m.replyTo === undefined || m.replyTo === null || m.replyTo === "" ? "" : m.replyTo;
    // a line break in a subject or address could add a header, so it is refused, never cleaned
    if (!/[^ ]/.test(subject) || /[\u0000-\u001f\u007f\u2028\u2029]/.test(subject) || Buffer.byteLength(subject) > MAIL_MAX.subject || !/[^ \t\n]/.test(text) || /[\u0000-\u0008\u000b-\u001f\u007f]/.test(text) || Buffer.byteLength(text) > MAIL_MAX.text || (replyTo !== "" && !isMailAddress(replyTo))) return { queued: 0, reason: "refused" };
    const { language } = this.mailWords(p);
    const mail = list.map((to) => ({ plugin: p.id, to, subject, text, replyTo, ...(language === "en" ? {} : { language }) }));
    // what an atomic operation says is only true once it is kept
    if (this.currentTx && this.currentTx.atomic) this.currentTx.__mail.push(...mail); else for (const one of mail) this.deliverMail(one);
    return { queued: mail.length };
  }
  async persistConfig(p) {
    // the plugin's record (spec/03): one JSON document per plugin in the system config folder
    if (!this.tracesFiles) this.trace("write", { scope: "system", path: `plugins/${p.id}.json` });
  }
  async saveConfig(id, values) {
    const p = this.get(id);
    // an address with a typo would only show as mail that never comes
    for (const f of p.form) {
      if (f["x-mail-recipients"] !== true || !Object.hasOwn(values, f.property)) continue;
      const { wrong, many } = mailAddresses(values[f.property]);
      if (wrong !== null) return { status: 422, body: { error: `${[...wrong].slice(0, 60).join("")} is not an email address` } };
      if (many) return { status: 422, body: { error: `Use at most ${MAIL_MAX.recipients} email addresses` } };
    }
    const subject = { plugin: id, scope: "system", values: { ...p.settings, ...values } };
    const before = await this.fire("config.before.save", subject, { previous: { ...p.settings }, configOf: id });
    if (before.veto) return { status: before.veto.status || 409, body: { error: before.veto.message } };
    const prev = { ...p.settings };
    p.settings = { ...before.subject.values };
    for (const k of Object.keys(values)) p.explicit.add(k);
    // the settings are written before config.after.save fires, so an after hook finds them saved
    await this.persistConfig(p);
    await this.fire("config.after.save", { ...before.subject }, { previous: prev, configOf: id });
    if (p.status === "active" || p.status === "inactive") await this.refreshStatus(p);
    return { status: 200, body: { status: p.status }, warnings: before.warnings || [] };
  }

  // ---- stores ----
  storeKey(p, id) {
    const s = p.stores[id];
    if (!s) throw new Error(`${p.id}: unknown store "${id}"`);
    if (SITE_SCOPES.includes(s.scope)) this.requireSite(`${p.id}: store "${id}" (${s.scope} scope)`);
    return `${p.id}:${s.scope}:${["site", "siteData", "manifest"].includes(s.scope) ? this.site.id : "-"}:${id}`;
  }
  readStore(p, id) {
    const s = p.stores[id];
    if (!s) throw new Error(`${p.id}: unknown store "${id}"`);
    if (p.storeOverrides && id in p.storeOverrides) return structuredClone(p.storeOverrides[id]);
    if (s.scope === "package") return readAny(join(p.dir, "data", s.file));
    if (s.scope === "manifest") { this.requireSite(`${p.id}: store "${id}" (manifest scope)`); const v = getPath(this.records.site[this.site.id], `metadata.plugins.${p.id}.${id}`); return v === undefined ? null : structuredClone(v); }
    const v = this.memory.get(this.storeKey(p, id));
    return v === undefined ? null : structuredClone(v);
  }
  writeStore(p, id, value) {
    if (p.stores[id] && p.stores[id].scope === "package") throw new Error(`${p.id}: store "${id}" is read-only (package scope)`);
    if (this.currentTx && this.currentTx.__trace && p.stores[id]) {
      const place = this.storePlace(p, id);
      // the resolver decides where a site-bound store goes; without a site there is nowhere, and nothing is written
      if (SITE_SCOPES.includes(p.stores[id].scope) && !this.site) { this.trace("write", { ...place, result: "refused" }); }
      else { this.traceResolve(p, id); if (!this.tracesFiles) this.trace("write", place); }
    }
    if (p.storeOverrides) delete p.storeOverrides[id];
    if (p.stores[id] && p.stores[id].scope === "manifest") { this.requireSite(`${p.id}: store "${id}" (manifest scope)`); this.bump("site", this.site.id); const site = this.records.site[this.site.id]; site.metadata = site.metadata || {}; site.metadata.plugins = site.metadata.plugins || {}; site.metadata.plugins[p.id] = { ...(site.metadata.plugins[p.id] || {}), [id]: structuredClone(value) }; return; }
    this.memory.set(this.storeKey(p, id), structuredClone(value));
  }

  // ctx.storage.update (spec/04): read, change and write one store as a single step. Updates of the same store
  // queue behind each other, so two requests that each add one vote end with two votes; a read followed by a write
  // can lose one. A backend with several processes (haxcms-php) takes a file lock for the same span.
  async updateStore(p, id, fn) {
    if (p.stores[id] && p.stores[id].scope === "package") throw new Error(`${p.id}: store "${id}" is read-only (package scope)`);
    const key = this.storeKey(p, id);
    const before = this.storeLocks.get(key) || Promise.resolve();
    let release;
    const mine = before.then(() => new Promise((r) => { release = r; }));
    this.storeLocks.set(key, mine);
    const waitFrom = Date.now();
    await before;
    const place = this.currentTx && this.currentTx.__trace ? this.storePlace(p, id) : null;
    if (place) this.trace("lock", { lock: "acquired", scope: place.scope, path: place.path, waitedMs: Date.now() - waitFrom });
    try {
      const next = await fn(this.readStore(p, id));
      if (next !== undefined) this.writeStore(p, id, next);
      return next === undefined ? this.readStore(p, id) : structuredClone(next);
    } finally {
      if (place) this.trace("lock", { lock: "released", scope: place.scope, path: place.path });
      release();
      if (this.storeLocks.get(key) === mine) this.storeLocks.delete(key);
    }
  }

  // A front-end file of a plugin, for GET .../plugins/<id>/assets/<path> (spec/07, assets). Only files under
  // frontend/dist of a plugin that is on, with an extension from the list, and (once `hax plugin build` has written
  // the manifest's `assets`) only the files that list names. Returns { status, file, type } or { status: 404 }:
  // every refusal is the same 404, so the route says nothing about what exists.
  asset(pluginId, path) {
    const none = { status: 404 };
    const p = this.get(String(pluginId));
    if (!p || !(p.status === "active" || p.status === "inactive")) return none;
    const rel = String(path || "");
    if (!rel || rel.includes("\\") || rel.includes("\0") || rel.split("/").some((seg) => seg === "" || seg === "." || seg === ".." || seg.startsWith("."))) return none;
    const type = ASSET_TYPES[rel.slice(rel.lastIndexOf(".")).toLowerCase()];
    if (!type) return none;
    const base = join(p.dir, "frontend", "dist");
    const file = join(base, ...rel.split("/"));
    if (!file.startsWith(base + sep) || !existsSync(file) || !statSync(file).isFile()) return none;
    // a link that leaves frontend/dist is not served
    if (!realpathSync(file).startsWith(realpathSync(base) + sep)) return none;
    if (Array.isArray(p.manifest.assets)) {
      const entry = p.manifest.assets.find((a) => a && a.id === rel);
      if (!entry) return none;
      // a file changed since the build is not what was packaged, reviewed or signed
      if (entry.hash !== `sha256-${createHash("sha256").update(readFileSync(file)).digest("base64")}`) return none;
    }
    return { status: 200, file, type };
  }

  // ---- other sites, read-only (ctx.sites, spec/13 section 4a) ----
  // A backend replaces these two. openableSites: the sites the person asking (this.user) can open, all of them or the
  // one named, as { name, path, url, site (its site.json), remixedFrom? }; none without a user. It is the only place
  // access is decided, so it answers from core's own access check. siteContent: the stored HTML of one page (its entry
  // in site.json) of a site openableSites returned, or null.
  async openableSites(name = null) {
    const id = this.user && this.user.id;
    if (!id) return [];
    return this.otherSites.filter((s) => (name === null || s.name === name) && (!s.access || s.access.includes(id)));
  }
  async siteContent(s, item) {
    return s.content && Object.hasOwn(s.content, item.id) ? s.content[item.id] : null;
  }
  /** ctx.sites for one plugin call. A site is read once per call, so its pages are all from the same site.json. */
  sitesFor(p) {
    const opened = new Map();
    const allowed = () => {
      if (!(p.manifest.capabilities || []).includes("sites:read")) throw new Error(`${p.id} needs the sites:read capability to read this HAXcms's sites`);
      if (this.site) throw new Error("ctx.sites: only the system engine reads across sites; a site's engine reads its own site");
    };
    const open = async (name) => {
      allowed();
      const key = String(name);
      if (!opened.has(key)) {
        const [s] = await this.openableSites(key);
        opened.set(key, s ? { s, items: new Map(((s.site && s.site.items) || []).filter((i) => i && textOr(i.id)).map((i) => [i.id, i])) } : null);
      }
      return opened.get(key);
    };
    return {
      list: async () => { allowed(); return (await this.openableSites()).map(siteSummary).sort((a, b) => (a.name < b.name ? -1 : a.name > b.name ? 1 : 0)); },
      get: async (name) => { const o = await open(name); return o ? { ...siteSummary(o.s), pages: sitePages(o.s.site) } : null; },
      content: async (name, pageId) => {
        const o = await open(name);
        // only a page the site lists: an id never reaches a file path on its own
        const item = o && o.items.get(String(pageId));
        const html = item ? await this.siteContent(o.s, item) : null;
        return typeof html === "string" ? html : null;
      },
    };
  }

  // ---- ctx (spec/13 section 4) ----
  userFor(p) {
    if (!this.user) return null;
    const full = (p.manifest.capabilities || []).includes("users:full");
    const out = {};
    for (const [k, v] of Object.entries(this.user)) if (k !== "passwordHash" && k !== "tokens" && (full || LIMITED_USER.includes(k))) out[k] = v;
    return out;
  }

  /** The visitor an operation gets: the person signed in to edit, else who the deployment says it is. Never a role. */
  visitorOf(visitor, credentials) {
    const from = credentials !== "none" && this.user ? this.user : visitor;
    const id = from && typeof from.id === "string" ? from.id.trim() : "";
    return id === "" ? null : { id, displayName: typeof from.displayName === "string" && from.displayName.trim() !== "" ? from.displayName : id };
  }

  makeCtx(p, extras = {}) {
    const backend = this;
    const warnings = [];
    const readRevs = new Map();
    const revKey = (type, record) => `${type}:${type === "site" ? record.id || backend.site.id : record.id || record.uuid}`;
    // a copy read before someone else changed the record is refused rather than silently overwriting their change
    const staleSave = (type, record) => {
      const key = revKey(type, record);
      const id = key.slice(type.length + 1);
      if (!readRevs.has(key) || readRevs.get(key) === backend.rev(type, id)) return null;
      backend.log.push({ level: "error", plugin: p.id, message: `stale ${type} ${id}: changed since it was read; re-read and try again` });
      return { record: structuredClone((backend.records[type] || {})[id]), conflict: true };
    };
    const savedNow = (type, record) => { const key = revKey(type, record); readRevs.set(key, backend.rev(type, key.slice(type.length + 1))); };
    const tx = extras.transaction || backend.currentTx || { id: `t${Date.now()}`, origin: "implicit", bulk: false, operations: [], marks: {} };
    // what belongs to this one call (the host of its input URL); kept off the ctx a plugin sees
    const call = extras.call || { inputHost: null };
    const ctx = {
      subject: extras.subject,
      previous: extras.previous,
      // entity hooks: the concrete type (a subscription to file also sees mediaItem, which extends it)
      entityType: extras.entityType || null,
      request: extras.request,
      veto: (message, status = 409) => ({ __veto: true, message, status }),
      warn: (message, severity = "warning") => { warnings.push({ message, severity }); },
      // status 503 says "come back later" (maintenance); a finished page is 200 otherwise (spec/06)
      respond: (html, status = 200) => ({ __respond: html, ...(status === 503 ? { __status: 503 } : {}) }),
      settings: Object.freeze(backend.effectiveSettings(p)),
      // a plugin's own read is traced here, not in readStore, which core also uses to hand state to other runtimes
      storage: { read: async (id) => { if (backend.currentTx && backend.currentTx.__trace && p.stores[id]) backend.trace("read", backend.storePlace(p, id)); return backend.readStore(p, id); }, write: async (id, v) => backend.writeStore(p, id, v), update: async (id, fn) => backend.updateStore(p, id, fn) },
      package: {
        read: async (path, { binary = false } = {}) => {
          const full = normalize(join(p.dir, path));
          if (!full.startsWith(join(p.dir, "data") + sep)) throw new Error("package.read is limited to the plugin's data/ folder");
          return binary ? readFileSync(full) : readFileSync(full, "utf8");
        },
        // files under a folder of data/, recursively, as paths relative to that folder
        list: async (path) => {
          const base = normalize(join(p.dir, path));
          if (base !== join(p.dir, "data") && !base.startsWith(join(p.dir, "data") + sep)) throw new Error("package.list is limited to the plugin's data/ folder");
          const walk = (d, pre = "") => (existsSync(d) ? readdirSync(d).sort().flatMap((f) => (statSync(join(d, f)).isDirectory() ? walk(join(d, f), `${pre}${f}/`) : [`${pre}${f}`])) : []);
          return walk(base);
        },
      },
      haxcms: { ...backend.haxcms },
      plugin: { id: p.id, version: p.manifest.version, scope: "system" },
      // site.url: the public base URL with a trailing slash (site.json metadata.site.domain, else the deployment's)
      site: backend.siteInfo(),
      now: () => backend.now,
      user: backend.userFor(p),
      // who is using the site (spec/05): set by call() for an operation that asks, null everywhere else
      visitor: null,
      log: Object.fromEntries(["info", "warn", "error"].map((level) => [level, (message, data) => backend.log.push({ level, plugin: p.id, message, data })])),
      fetch: async (url, init = {}) => backend.fetchFor(p, url, init, call),
      config: { save: async (values) => backend.saveConfig(p.id, values) },
      // mail through core (spec/13), to addresses an admin saved in the plugin's own settings and no others
      mail: { available: async () => backend.mailAvailableTo(p), link: async (path = "") => backend.mailLinkFor(p, path), text: async (key, values) => backend.mailTextFor(p, key, values), send: async (message) => backend.sendMailFor(p, message) },
      // the only sanctioned way to run a process (spec/13): commands outside the exec list are refused
      exec: async (cmd, args = [], opts = {}) => backend.execFor(p, cmd, args, opts),
      // an archive is base64, a file entry from input.files ({ data } or { upload }), as spec/13 says
      archive: {
        read: async (source, opts = {}) => insideArchive(backend.archiveSource(p, source), source?.inside, opts, (a) => readArchive(a, opts)),
        list: async (source, opts = {}) => insideArchive(backend.archiveSource(p, source), source?.inside, opts, (a) => listArchive(a, opts)),
        // { to: "files/<folder>", match? } -> { files: { path: bytes }, skipped: [{ entry, reason }] }; needs files:write
        extract: async (source, opts = {}) => insideArchive(backend.archiveSource(p, source), source?.inside, opts, (a) => backend.extractToSite(p, a, opts)),
      },
      // an uploaded file that is no archive, as text (spec/13): the file entry from input.files, { data } or { upload }
      upload: { text: async (source, opts = {}) => readUploadText(source, backend.uploads, opts) },
      // call a core contract another plugin implements (a site importer hands markdown to import.file); the callee
      // runs with its own ctx and capabilities. Returns the implementer's result (or { error }).
      contracts: {
        call: async (name, op, input, opts = {}) => {
          // Security: a contract an administrator picks an implementer for is core's to call, so no plugin mails whom it likes
          if ((CORE_CONTRACTS[name] || {}).dispatch === "picked") return { error: `${name} is called by core only` };
          try { const r = await backend.callContract(name, op, input, { only: opts.plugin }); return r.length ? r[0].result : { error: `no active implementer of ${name}` }; }
          catch (e) { return { error: e.message }; }
        },
      },
      // merged registries (core plus active plugins), read-only
      registries: { theme: async (element) => backend.themeEntry(element) },
      plugins: { contract: async (opts = {}) => backend.unifiedContract(opts), list: async () => backend.activeList(), skills: async (audience) => backend.pluginSkills(audience), operations: async (filter = {}) => backend.pluginOperations(filter), prompts: async () => backend.pluginPrompts() },
      files: {
        writeManaged: async (path, content) => backend.writeManaged(p, path, content),
        readManaged: async (path) => (backend.managed.get(path) || {}).content ?? null,
        // a site's own files (uploads) live under files/; needs files:write
        put: async (path, data) => backend.putSiteFile(p, path, data),
        remove: async (path) => backend.removeSiteFile(p, path),
      },
      assets: { url: (path) => backend.assetUrl(p, path) },
      entities: {
        get: async (type, id) => {
          backend.requireCap(p, type, "read");
          if (["site", "region", "template", "page", "file"].includes(type)) backend.requireSite(`${type} records`);
          const key = type === "site" ? id || backend.site.id : id;
          const r = backend.recordOf(type, key);
          readRevs.set(`${type}:${key}`, backend.rev(type, key));
          return r ? structuredClone(r) : null;
        },
        // query `listed: true` on pages: what an anonymous visitor can open (published, not hidden from the menu, not a
        // fragment such as region content); feeds, sitemaps, search and llms.txt all use the same rule (spec/13)
        list: async (type, query = {}) => { backend.requireCap(p, type, "read"); if (["site", "region", "template", "page", "file"].includes(type)) backend.requireSite(`${type} records`); return backend.listRecords(type, query).map((r) => structuredClone(r)); },
        delete: async (type, id) => { backend.requireCap(p, type, "write"); if (["site", "region", "template", "page", "file"].includes(type)) backend.requireSite(`${type} records`); return backend.deleteEntity(type, id); },
        // the installed plugin that ships a record, whether or not it is on (spec/04, Shipped records)
        shippedBy: async (type, id) => backend.shippedBy(type, id),
        // what active plugins' entities declare a view can use (spec/04, What a view can use)
        views: async () => backend.entityViews(),
        // the fields active plugins add to a core record that a view can use (spec/04, What a view can use)
        viewFields: async (type) => backend.entityViewFields(type),
        save: async (type, record) => {
          backend.requireCap(p, type, "write");
          if (["site", "region", "template", "page", "file"].includes(type)) backend.requireSite(`${type} records`);
          const stale = staleSave(type, record);
          if (stale) return stale;
          const r = await backend.saveEntity(type, record);
          savedNow(type, record);
          return r;
        },
        // many records of one type with one write of the store that holds them; answers what save would for each, in order
        saveMany: async (type, records) => {
          backend.requireCap(p, type, "write");
          if (["site", "region", "template", "page", "file"].includes(type)) backend.requireSite(`${type} records`);
          if (!Array.isArray(records)) throw new Error("entities.saveMany takes a list of records");
          const r = await backend.saveEntities(type, records, { refuse: (record) => staleSave(type, record), put: (record) => savedNow(type, record) });
          for (const [i, record] of records.entries()) if (!r[i].conflict) savedNow(type, record);
          return r;
        },
      },
      // this HAXcms's sites, read-only and only the ones the user can open (spec/13 section 4a); needs sites:read
      sites: backend.sitesFor(p),
      pluginEnabled: (id) => backend.active(id),
      transaction: Object.defineProperty(tx, "run", { value: (fn, opts = {}) => backend.transaction(fn, opts), enumerable: false, configurable: true }),
      hooks: {
        fire: async (name, subject, opts = {}) => {
          const core = CORE_HOOKS.find((c) => c.name === name);
          if (!p.hookDefs[name] && !(core && core.definedBy === p.id)) throw new Error(`${p.id} can only fire hooks it defines (not "${name}")`);
          return backend.fire(name, subject, { ...opts, transaction: tx });
        },
      },
      __warnings: warnings,
    };
    (backend.ctxCalls || (backend.ctxCalls = new WeakMap())).set(ctx, call);
    return ctx;
  }

  // skills of active plugins for one audience, with their files (SKILL.md first); .md/.json/.txt only
  pluginSkills(audience) {
    const out = [];
    for (const x of this.plugins.filter((q) => q.status === "active")) for (const sk of x.manifest.skills || []) {
      if (sk.audience !== audience) continue;
      const dir = join(x.dir, "skills", sk.name);
      if (!existsSync(join(dir, "SKILL.md"))) continue;
      const md = readFileSync(join(dir, "SKILL.md"), "utf8");
      const fm = /^---\n([\s\S]*?)\n---/.exec(md);
      const meta = fm ? parse(fm[1]) : {};
      const walk = (d, pre = "") => readdirSync(d).sort().flatMap((f) => (statSync(join(d, f)).isDirectory() ? walk(join(d, f), `${pre}${f}/`) : [`${pre}${f}`]));
      const files = walk(dir).filter((f) => /\.(md|json|txt)$/.test(f)).sort((a, b) => (a === "SKILL.md" ? -1 : b === "SKILL.md" ? 1 : a.localeCompare(b))).map((f) => ({ path: f, content: readFileSync(join(dir, f), "utf8") }));
      out.push({ plugin: x.id, name: sk.name, description: meta.description || "", files });
    }
    return out;
  }
  // managed files: only with output:managedFiles and only paths matching the manifest's managedFiles patterns
  writeManaged(p, path, content) {
    const caps = p.manifest.capabilities || [];
    if (!caps.includes("output:managedFiles")) throw new Error(`${p.id} needs output:managedFiles to write ${path}`);
    const ok = (p.manifest.managedFiles || []).map((x) => (typeof x === "string" ? x : x.path)).some((pat) => new RegExp("^" + pat.replace(/[.+^${}()|[\]\\]/g, "\\$&").replace(/\*\*/g, "\u0000").replace(/\*/g, "[^/]*").replace(/\u0000/g, ".*") + "$").test(path));
    if (!ok || path.includes("..")) throw new Error(`${p.id} may not write ${path}: not in its managedFiles`);
    const owner = this.managed.get(path);
    if (owner && owner.plugin !== p.id) throw new Error(`${path} is managed by ${owner.plugin}`);
    this.managed.set(path, { plugin: p.id, content: String(content) });
    if (!this.tracesFiles) this.trace("write", { scope: "site", path });
    return { path };
  }
  sitePath(p, path) {
    const clean = String(path).replace(/^\/+/, "");
    if (!/^files\/[A-Za-z0-9._\/-]+$/.test(clean) || clean.includes("..")) throw new Error(`${p.id}: site files live under files/ (${path})`);
    // Security: files/ is served to visitors, so a plugin's file is held to what an upload is. No part of the path
    // starts with a dot (.htaccess, .user.ini: files that change how the server treats the folder), and the name
    // carries no extension a server may run. Refused, never renamed: the plugin asked for that exact path.
    const segments = clean.split("/");
    if (segments.some((part) => part.startsWith("."))) throw new Error(`${p.id}: no part of a site file's path starts with a dot (${path})`);
    if (segments[segments.length - 1].toLowerCase().split(".").slice(1).some((ext) => EXECUTABLE_FILE_EXTENSIONS.has(ext))) throw new Error(`${p.id}: a site file is never a script the server may run (${path})`);
    this.requireSite(`${p.id}: site files`);
    return join(this.site.path, clean);
  }
  putSiteFile(p, path, data) {
    this.requireCap(p, "file", "write");
    const full = this.sitePath(p, path);
    this.rememberFile(full);
    mkdirSync(dirname(full), { recursive: true });
    writeFileSync(full, Buffer.isBuffer(data) ? data : Buffer.from(String(data), "base64"));
    return { path };
  }
  // An archive as ctx.archive takes it: base64, a file entry from input.files, or { file: "files/<path>" }, a file
  // already in the site (an author's upload), read in place; that needs files:read and follows the site file rules.
  archiveSource(p, source) {
    if (source && typeof source === "object" && !Buffer.isBuffer(source) && typeof source.file === "string") {
      this.requireCap(p, "file", "read");
      return { path: this.sitePath(p, source.file) };
    }
    return zipSource(source, this.uploads);
  }
  // ctx.archive.extract (spec/13): entries of an archive written under a folder of the site's files/, each streamed
  // from the archive under the per-entry guards, so the archive never passes through the plugin. Needs files:write.
  async extractToSite(p, source, opts = {}) {
    this.requireCap(p, "file", "write");
    const to = String(opts.to || "").replace(/^\/+/, "").replace(/\/+$/, "");
    // the folder is held to what a site file's path is (sitePath refuses it otherwise), before anything is read
    this.sitePath(p, `${to}/x`);
    const plan = await planArchiveExtract(source, to, opts);
    const files = {};
    const wanted = plan.write.map((w) => {
      const full = this.sitePath(p, w.path);
      this.rememberFile(full);
      mkdirSync(dirname(full), { recursive: true });
      return { entry: w.entry, dest: full };
    });
    (await extractArchiveEntries(source, wanted, opts)).forEach((done, i) => {
      if (done.problem !== undefined) throw new Error(done.problem);
      files[plan.write[i].path] = done.bytes;
    });
    return { files, skipped: plan.skipped };
  }
  rememberFile(full) {
    const snap = this.currentTx && this.currentTx.__snap;
    if (snap && !snap.files.has(full)) snap.files.set(full, existsSync(full) ? readFileSync(full) : null);
  }
  removeSiteFile(p, path) {
    this.requireCap(p, "file", "write");
    const full = this.sitePath(p, path);
    this.rememberFile(full);
    try { rmSync(full); return { removed: true }; } catch { return { removed: false }; }
  }
  // operations of active plugins, for discovery (the MCP plugin lists those with x-hax-mcp)
  pluginOperations({ mcp } = {}) {
    const out = [];
    for (const x of this.plugins.filter((q) => q.status === "active")) {
      if (!x.manifest.openapi) continue;
      const api = readAny(join(x.dir, x.manifest.openapi));
      for (const [path, verbs] of Object.entries(api.paths || {})) for (const [verb, op] of Object.entries(verbs)) {
        if (!op || !op.operationId) continue;
        if (mcp && op["x-hax-mcp"] !== true) continue;
        const scope = op["x-hax-scope"] || api["x-hax-scope"] || "site";
        out.push({ plugin: x.id, operationId: op.operationId, method: verb.toUpperCase(), path: `${scope === "system" ? "/system/api" : "/x/api"}/v1/plugins/${x.id}${path}`, summary: op.summary || "", readOnly: verb === "get", mcp: op["x-hax-mcp"] === true });
      }
    }
    return out;
  }
  // prompts of active plugins: docs/prompts.yaml, then register.before.prompts (spec/07, plugin screen)
  staticPrompts() {
    const list = [];
    for (const x of this.plugins.filter((q) => q.status === "active")) if (x.manifest.docs && x.manifest.docs.prompts && existsSync(join(x.dir, x.manifest.docs.prompts))) list.push(...(readAny(join(x.dir, x.manifest.docs.prompts)).prompts || []).map((pr) => ({ plugin: x.id, ...pr })));
    return list;
  }
  async pluginPrompts() {
    if (this.collectingPrompts) return this.collectingPrompts; // a prompts hook asking for prompts gets the list so far
    let list = this.staticPrompts();
    this.collectingPrompts = list;
    try { list = (await this.fire("register.before.prompts", list)).subject; } finally { this.collectingPrompts = null; }
    return list;
  }
  activeList() {
    // implements: contract names only (an entry may be { name, accepts }), so a contract's definer can list its implementers
    return this.plugins.filter((x) => x.status === "active").map((x) => ({ id: x.id, version: x.manifest.version, privacy: this.effectivePrivacy(x), capabilities: x.manifest.capabilities || [], skills: x.manifest.skills || [], implements: (x.manifest.implements || []).map((i) => (typeof i === "string" ? i : i.name)) }));
  }
  assetUrl(p, path) {
    if (!/^frontend\/dist\/[A-Za-z0-9._\/-]+$/.test(path) || path.includes("..")) throw new Error(`${p.id}: assets.url only serves files under frontend/dist`);
    return `x/api/v1/plugins/${p.id}/assets/${path.slice("frontend/dist/".length)}`;
  }

  /**
   * Front-end delivery (spec/07, Delivery to the editor and pages): what the editor and the page shell load from
   * plugins, with every plugin file as an absolute URL under `baseUrl`, the site's own base URL
   * (https://host/sites/demo/). A backend merges these into payloads it already serves: `autoloader`, `apps` and
   * `stax` into the appstore, `registry` into the site's wc-registry.json, `merlin` and `admin` into the site
   * contributions. Blocks, apps, stax, Merlin and admin elements come from active plugins only; `registry` keeps every
   * installed plugin's elements, so blocks already placed keep rendering after their plugin is turned off.
   * `siteToken` is added as the X-HAXCMS-Site-Token header of apps whose connection points at their own routes. On the
   * system engine (`scope: "system"`, the default with no site) files are under system/api/ and `baseUrl` is the
   * HAXcms root.
   */
  frontEnd(baseUrl, { siteToken = "", scope = this.site ? "site" : "system" } = {}) {
    const base = new URL(String(baseUrl || ""));
    if (!/^https?:$/.test(base.protocol)) throw new Error("frontEnd needs an http(s) base URL");
    const root = base.href.replace(/\/?$/, "/");
    // the system engine (the dashboard, no site) serves the same assets under its own namespace (spec/07 8.2)
    const api = scope === "system" ? "system/api/" : "x/api/";
    const fileUrl = (p, path) => (String(path).startsWith("frontend/dist/") ? root + api + this.assetUrl(p, path).slice("x/api/".length) : path);
    const active = this.plugins.filter((x) => x.status === "active");
    const registryFiles = (p, name) => {
      const d = join(p.dir, "registries", name);
      return existsSync(d) ? readdirSync(d).filter((f) => /\.(ya?ml|json)$/.test(f)).sort().map((f) => readAny(join(d, f))) : [];
    };
    const autoloader = {};
    const admin = [];
    // what the blocks that are on tell learner progress (Element roles), by tag
    const vocabulary = new Map();
    for (const x of active) {
      for (const e of this.elements(x)) {
        if (e.role === "block") {
          const entry = { import: fileUrl(x, e.path) };
          if (e.haxProperties) entry.haxProperties = readAny(join(x.dir, e.haxProperties));
          autoloader[e.tag] = entry;
          const tracked = scope === "site" ? xapiEntry(e) : null;
          if (tracked && !vocabulary.has(e.tag)) vocabulary.set(e.tag, tracked);
        } else if (e.role === "admin") admin.push({ plugin: x.id, tag: e.tag, import: fileUrl(x, e.path), ...(x.admin && x.admin.screen && x.admin.screen.element === e.tag ? { screen: true } : {}) });
      }
    }
    // relative to the registry's own address (.../plugins/elements.json), like a static copy's registry
    const registryPath = (p, path) => (String(path).startsWith("frontend/dist/") ? "./" + this.assetUrl(p, path).slice("x/api/v1/plugins/".length) : path);
    const registry = Object.fromEntries(this.plugins.filter((x) => x.status !== "refused").flatMap((x) => this.elements(x).map((e) => [e.tag, registryPath(x, e.path)])).sort(([a], [b]) => a.localeCompare(b)));
    const apps = [];
    const stax = [];
    for (const x of active) {
      for (const frag of registryFiles(x, "appstore")) {
        for (const app of frag.apps || []) {
          const c = app.connection || {};
          const own = `/v1/plugins/${x.id}`;
          // an app pointing at the plugin's own routes is rewritten to this site's API, like core's Local files app
          if (typeof c.url === "string" && (c.url === own || c.url.startsWith(`${own}/`))) {
            apps.push({ ...app, connection: { ...c, protocol: base.protocol.slice(0, -1), url: `${base.host}${new URL(root).pathname}x/api${c.url}`, headers: { ...(c.headers || {}), ...(siteToken ? { "X-HAXCMS-Site-Token": siteToken } : {}) } } });
          } else apps.push(app);
        }
        stax.push(...(frag.stax || []));
      }
    }
    const merlin = active.flatMap((x) => registryFiles(x, "merlin").map((d) => {
      const out = { plugin: x.id, option: d.option };
      if (d.program) out.program = d.program.kind === "module" ? { ...d.program, module: fileUrl(x, d.program.module) } : d.program;
      return out;
    }));
    // WebMCP tools work on the site in the tab; one with a problem, or a name already taken, is left out (7.3)
    const webmcp = [];
    if (scope === "site") {
      for (const x of active) {
        const files = registryFiles(x, "webmcp");
        if (!files.length || !x.manifest.openapi) continue;
        const api = readAny(join(x.dir, x.manifest.openapi));
        for (const d of files) {
          const tool = webmcpTool(x.id, d, api);
          if (tool && !webmcp.some((t) => t.name === tool.name)) webmcp.push(tool);
        }
      }
    }
    const xapi = Object.fromEntries([...vocabulary].sort(([a], [b]) => (a < b ? -1 : 1)));
    return { autoloader, registry, apps, stax, merlin, admin, webmcp, xapi };
  }

  // ---- rebuild (spec/07 managed files): plugins mark fragment pages, then write their own files ----
  async rebuild(reason = "save") {
    this.requireSite("rebuild");
    const before = await this.fire("rebuild.before", { scope: "site", siteId: this.site.id, reason, fragments: [] });
    if (before.veto) return { status: before.veto.status || 409, body: { error: before.veto.message } };
    const fragments = [...new Set(before.subject.fragments || [])];
    this.fragments = fragments;
    const pages = Object.values(this.records.page || {});
    const listed = pages.filter((pg) => this.isListed(pg));
    let llms = listed.map((pg) => `- [${pg.title}](${pg.slug || pg.id})`).join("\n");
    // authoring side: the block list comes from active plugins only; the element registry keeps every installed
    // element so placed blocks keep hydrating after their pack is turned off (spec/07)
    const blocks = this.plugins.filter((x) => x.status === "active").flatMap((x) => this.elements(x).filter((e) => e.role === "block").map((e) => e.tag)).sort();
    const registry = Object.fromEntries(this.plugins.filter((x) => x.status !== "refused").flatMap((x) => this.elements(x).map((e) => [e.tag, e.path.startsWith("frontend/dist/") ? this.assetUrl(x, e.path) : e.path])).sort(([a], [b]) => a.localeCompare(b)));
    await this.fire("rebuild.after", { scope: "site", siteId: this.site.id, reason, files: ["llms.txt", "wc-registry.json", "appstore.json"] });
    // advertised managed files of active plugins (written during rebuild.after) are listed; core names none itself
    const resources = this.plugins.filter((x) => x.status === "active").flatMap((x) => (x.manifest.managedFiles || []).filter((e) => typeof e === "object" && e.title && this.managed.has(e.path)).map((e) => `- [${e.title}](${e.path})`));
    if (resources.length) llms += `\n\n## Resources\n${resources.join("\n")}`;
    const appstore = this.plugins.filter((x) => x.status === "active").flatMap((x) => { const d = join(x.dir, "registries/appstore"); return existsSync(d) ? readdirSync(d).filter((f) => f.endsWith(".json")).sort().flatMap((f) => readAny(join(d, f)).apps || []) : []; });
    return { status: 200, body: { fragments, llms, blocks, registry, apps: appstore.map((a) => a.details && a.details.title).filter(Boolean) } };
  }

  // ---- core entities (spec/13 ctx.entities) ----
  requireCap(p, type, action) {
    // regions and templates are the site's own config (spec/13, region records), under the site capabilities
    if (type === "template" && action !== "read") throw new Error("template records are read only");
    const area = { site: "site", region: "site", template: "site", page: "items", file: "files", config: "settings" }[type];
    if (!area) return;
    const caps = p.manifest.capabilities || [];
    const ok = caps.includes(`${area}:${action}`) || (action === "read" && caps.includes(`${area}:write`));
    if (!ok) throw new Error(`${p.id} needs the ${area}:${action} capability to ${action} ${type} records`);
  }
  // pages and site.json are files in a HAXcms site; writing them lets plugins that work with files (git) see real changes
  writeToDisk(type, record) {
    if (!this.site) return;
    try {
      if (type === "page") { const d = join(this.site.path, "pages", String(record.id)); mkdirSync(d, { recursive: true }); writeFileSync(join(d, "index.html"), String(record.content ?? record.title ?? "")); }
      if (type === "site") writeFileSync(join(this.site.path, "site.json"), JSON.stringify(record, null, 2));
    } catch { /* the folder is a stand-in; ignore */ }
  }
  // ---- plugin entity storage (spec/04): a plugin entity with `store:` lives in that data store of its plugin ----
  // the plugin and store that hold an entity type's records: the type's own `store`, else the nearest parent's
  // that names one; null for core types and plugin types without a store
  pluginEntityStore(type) {
    for (const t of this.lineage(type).reverse()) {
      for (const p of this.plugins) {
        const def = p.entities && p.entities[t];
        if (def && def.store && p.stores[def.store]) return { p, store: def.store };
      }
    }
    return null;
  }
  // every entity type kept in one plugin store
  typesInStore(p, store) {
    const out = new Set();
    for (const x of this.plugins) for (const t of Object.keys(x.entities || {})) {
      const held = this.pluginEntityStore(t);
      if (held && held.p === p && held.store === store) out.add(t);
    }
    return [...out].sort();
  }
  // write the records of every type held in the same store as `type`: one document, entity type -> primary key ->
  // record, written whole like any store (atomic, spec/04 4.2)
  persistPluginEntities(type) {
    const held = this.pluginEntityStore(type);
    if (!held) return;
    if (SITE_SCOPES.includes(held.p.stores[held.store].scope) && !this.site) return;
    const doc = {};
    for (const t of this.typesInStore(held.p, held.store)) {
      const records = this.records[t] || {};
      if (Object.keys(records).length) doc[t] = Object.fromEntries(Object.keys(records).sort().map((k) => [k, structuredClone(records[k])]));
    }
    this.writeStore(held.p, held.store, doc);
  }
  // read plugin entity records back from their stores, for every active plugin. `replace` drops what is held in
  // memory first (a reload reads what was stored); otherwise records seeded for a case are kept.
  hydratePluginEntities({ replace = false } = {}) {
    const done = new Set();
    for (const p of this.plugins) {
      if (p.status !== "active") continue;
      for (const t of Object.keys(p.entities || {})) {
        const held = this.pluginEntityStore(t);
        if (!held || held.p !== p) continue;
        const key = `${p.id}:${held.store}`;
        if (done.has(key)) continue;
        done.add(key);
        if (SITE_SCOPES.includes(p.stores[held.store].scope) && !this.site) continue;
        const types = this.typesInStore(p, held.store);
        if (replace) for (const x of types) this.records[x] = {};
        const doc = this.readStore(p, held.store);
        if (!doc || typeof doc !== "object" || Array.isArray(doc)) continue;
        for (const x of types) {
          const records = doc[x];
          if (!records || typeof records !== "object" || Array.isArray(records)) continue;
          this.records[x] = this.records[x] || {};
          for (const [id, r] of Object.entries(records)) if (!(id in this.records[x])) this.records[x][id] = structuredClone(r);
        }
      }
    }
  }
  // what is stored, not what was last held in memory (conformance `reload` step, spec/13 section 9). A real backend
  // re-reads its core records too.
  async reload() {
    this.hydratePluginEntities({ replace: true });
  }
  // a fresh engine for the same site, as the next request gets (conformance `restart` step): it shares only what
  // this one stored, and is loaded with the same plugins and settings but no seeded stores or records. A backend
  // built on this one (a real host) re-reads its own storage instead, through reload().
  async restart() {
    if (this.constructor !== MemoryBackend || !this.loadedWith) {
      await this.reload();
      return this;
    }
    const next = new MemoryBackend({ haxcmsVersion: this.haxcms.version, runtime: this.runtime, site: this.site, user: this.user, hookTimeout: this.hookTimeout, target: this.target, knowsVisitors: this.knowsVisitors, hasUrl: this.hasUrl });
    next.memory = this.memory;
    next.now = this.now;
    next.execFakes = this.execFakes;
    next.fetchFakes = this.fetchFakes;
    next.urlAliases = this.urlAliases;
    await next.load(this.loadedWith.dirs, this.loadedWith.options);
    return next;
  }

  bump(type, id) { const k = `${type}:${id}`; this.revs.set(k, (this.revs.get(k) || 0) + 1); }
  rev(type, id) { return this.revs.get(`${type}:${id}`) || 0; }
  async saveEntity(type, record) {
    const put = await this.putEntity(type, record);
    if (put.refused) return put.refused;
    // a plugin's own entity is written to the store it declares, so it outlives this request (spec/04)
    this.persistPluginEntities(type);
    return this.announceSaved(type, put);
  }
  // ctx.entities.saveMany (spec/13): each record is checked, vetoed and announced on its own, as saveEntity does, but
  // the store that holds them is written once: after every before hook and before the first after hook, so an after
  // hook still means the record is stored. A record that throws ends the list; the ones before it are kept.
  async saveEntities(type, records, { refuse = () => null, put: onPut = () => {} } = {}) {
    const steps = [];
    let failed = null;
    for (const record of records) {
      try {
        const refused = refuse(record);
        const step = refused ? { refused } : await this.putEntity(type, record);
        if (!step.refused) onPut(record);
        steps.push(step);
      } catch (e) { failed = { error: e }; break; }
    }
    if (steps.some((s) => !s.refused)) this.persistPluginEntities(type);
    const out = [];
    for (const step of steps) out.push(step.refused || await this.announceSaved(type, step));
    if (failed) throw failed.error;
    return out;
  }
  // the first half of a save: the checks, the before hook and the record itself, all but the plugin store it is kept in.
  // Answers { refused } when the record was not taken.
  async putEntity(type, record) {
    if (["site", "region", "template", "page", "file"].includes(type)) this.requireSite(`${type} records`);
    if (type === "region") { const bad = regionRecordProblem(record); if (bad) throw new Error(`region record: ${bad}`); }
    const id = type === "site" ? record.id || this.site.id : record.id || record.uuid;
    const shipped = this.shippedVeto(type, id);
    if (shipped) return { refused: { record: null, veto: shipped, warnings: [] } };
    // `shipped` says where a record came from; it is never stored, so a copy of a shipped record is the site's own
    if (record.shipped !== undefined && this.shippableBy(type)) { record = { ...record }; delete record.shipped; }
    const store = (this.records[type] = this.records[type] || {});
    const previous = store[id] ? structuredClone(store[id]) : undefined;
    const op = previous ? "update" : "create";
    const before = await this.fire(`entity.before.${op}`, { ...record, id }, { entity: type, previous });
    if (before.veto) return { refused: { record: previous || null, veto: before.veto, warnings: before.warnings || [] } };
    const metaWarnings = this.checkPluginMetadata(type, before.subject);
    store[id] = structuredClone(before.subject);
    this.bump(type, id);
    await this.writeToDisk(type, store[id]); // a host may write asynchronously
    // the reference keeps records in memory and names where they would go; a host with real files
    // (tracesFiles) records each file it writes instead, and a plugin's own entity is only in the store above
    if (this.currentTx && this.currentTx.__trace && !this.tracesFiles && !this.pluginEntityStore(type)) this.trace("write", { entity: type, id: String(id), ...this.entityPlace(type, store[id]) });
    // before-hook warnings travel back to whoever saved (the editor shows them; spec/06)
    return { op, previous, record: structuredClone(store[id]), warnings: [...(before.warnings || []), ...metaWarnings] };
  }
  // the second half: the after hook, once the record is stored
  async announceSaved(type, { op, previous, record, warnings }) {
    const after = await this.fire(`entity.after.${op}`, record, { entity: type, previous });
    return { record: after.subject, warnings };
  }

  async deleteEntity(type, id) {
    const shipped = this.shippedVeto(type, id);
    if (shipped) return { deleted: false, veto: shipped };
    const store = this.records[type] || {};
    const previous = store[id];
    if (!previous) return { deleted: false };
    const before = await this.fire("entity.before.delete", structuredClone(previous), { entity: type });
    if (before.veto) return { deleted: false, veto: before.veto };
    delete store[id];
    this.bump(type, id);
    this.persistPluginEntities(type);
    if (this.currentTx && this.currentTx.__trace && !this.tracesFiles && !this.pluginEntityStore(type)) this.trace("delete", { entity: type, id: String(id), ...this.entityPlace(type, previous) });
    await this.fire("entity.after.delete", structuredClone(previous), { entity: type });
    return { deleted: true };
  }

  // ---- personal data (spec/04): core exports and erases personalData stores by user id ----
  personalStores() {
    const out = [];
    for (const p of this.plugins) for (const s of Object.values(p.stores)) if (s.personalData && s.scope !== "package" && (this.site || !SITE_SCOPES.includes(s.scope))) out.push({ p, s, key: s.userKey || "userId" });
    return out;
  }
  // export and erase are core operations with before/after hooks (spec/04); plugins that keep personal data outside
  // personalData stores answer through the privacy.export / privacy.delete contracts
  async exportUser(userId) {
    const before = await this.fire("user.before.export", { userId });
    if (before.veto) return { status: before.veto.status || 409, body: { error: before.veto.message } };
    const out = {};
    for (const { p, s, key } of this.personalStores()) {
      const v = this.readStore(p, s.id);
      const rows = Array.isArray(v) ? v : v && typeof v === "object" ? Object.values(v) : [];
      const mine = rows.filter((r) => r && r[key] === userId);
      if (mine.length) out[`${p.id}.${s.id}`] = mine;
    }
    for (const r of await this.callContract("privacy.export", "export", { userId })) if (r.result != null) out[r.plugin] = r.result;
    await this.fire("user.after.export", { userId, stores: Object.keys(out) });
    return { status: 200, body: out };
  }
  // one transaction, so a before hook can leave marks for its after hook (the records are gone by then)
  async eraseUser(userId) { return this.transaction(() => this.eraseUserNow(userId), { bulk: false, origin: "privacy" }); }
  async eraseUserNow(userId) {
    const before = await this.fire("user.before.erase", { userId });
    if (before.veto) return { status: before.veto.status || 409, body: { error: before.veto.message } };
    let removed = 0;
    const by = {};
    for (const { p, s, key } of this.personalStores()) {
      const v = this.readStore(p, s.id);
      let n = 0;
      if (Array.isArray(v)) { const keep = v.filter((r) => !(r && r[key] === userId)); n = v.length - keep.length; if (n) this.writeStore(p, s.id, keep); }
      else if (v && typeof v === "object") { const keep = Object.fromEntries(Object.entries(v).filter(([, r]) => !(r && r[key] === userId))); n = Object.keys(v).length - Object.keys(keep).length; if (n) this.writeStore(p, s.id, keep); }
      if (n) by[`${p.id}.${s.id}`] = n;
      removed += n;
    }
    for (const r of await this.callContract("privacy.delete", "delete", { userId })) { const n = (r.result && r.result.removed) || 0; if (n) by[r.plugin] = n; removed += n; }
    await this.fire("user.after.erase", { userId, removed: by });
    return { status: 200, body: { removed } };
  }

  // ---- upgrade steps (spec/13): every step newer than the installed version, in order ----
  async upgrade(id, fromVersion) {
    const p = this.get(id);
    let versions;
    if (this.runtime === "nodejs") versions = Object.keys((p.entry && p.entry.upgrades) || {});
    else versions = ((await this.invoke(p, "list", "__list_upgrades", this.makeCtx(p))).value || []).map((m) => m.replace(/^upgrade_/, "").replace(/_/g, "."));
    versions = versions.filter((v) => cmpVersion(v, fromVersion) > 0 && cmpVersion(v, p.manifest.version) <= 0).sort(cmpVersion);
    const subject = { id, version: p.manifest.version, scope: "system" };
    try {
      await this.transaction(async (tx) => {
        const b = await this.fire("plugin.before.upgrade", subject, { previous: fromVersion, strict: true, transaction: tx });
        if (b.veto) throw new Error(b.veto.message);
        for (const v of versions) {
          const ctx = this.makeCtx(p, { transaction: tx, previous: fromVersion });
          const r = this.runtime === "nodejs" ? { value: await p.entry.upgrades[v](ctx) } : await this.invoke(p, "upgrade", `upgrade_${v.replace(/\./g, "_")}`, ctx);
          this.log.push({ level: "info", plugin: id, message: `upgrade step ${v} ran` });
          if (r && r.missing) throw new Error(`upgrade step ${v} missing`);
        }
        await this.fire("plugin.after.upgrade", subject, { previous: fromVersion, transaction: tx });
      }, { bulk: true, origin: "upgrade" });
      return { status: 200, body: { id, ran: versions } };
    } catch (e) {
      p.status = "failed"; p.reason = `upgrade failed: ${e.message}`;
      this.log.push({ level: "error", plugin: id, message: p.reason });
      return { status: 409, body: { error: e.message, status: "failed" } };
    }
  }

  // ---- traces (spec/06, Traces) ----
  // A trace is recorded only while an active core or system plugin subscribes to transaction.after.end with
  // trace: true; with none, nothing below does any work. Events never hold bodies, header values, tokens, secret
  // settings, content, user names or absolute paths: only kinds, hook names, plugin ids, entity types and ids,
  // scopes, paths relative to their scope's root, lock steps and statuses.
  // traceSetting: the subscription asks only while that boolean setting of its plugin is on (the log plugin's
  // traces setting), so with it off core keeps no recorder
  // traceAll: record every transaction's trace whether or not a plugin subscribes, and keep each as a spec/06 export
  // line in exportedTraces (spec/06, Comparing engines in CI). A subscriber is still handed a trace only as before.
  traceWanted() {
    if (this.traceAll) return true;
    return this.plugins.some((p) => p.status === "active" && p.tier !== "site" && (p.manifest.hooks || []).some((h) => h && h.name === "transaction.after.end" && h.trace === true && (!h.traceSetting || (p.settings || {})[h.traceSetting] === true)));
  }
  // where a trace came from (spec/06, Traces): the client a request names in X-HAX-Client, as one of the names in
  // schema/trace-callers.json and a version matching its pattern; anything else is "unknown". The raw value is
  // never kept, and it is a claim, not a credential: nothing a request may do or gets back depends on it.
  static declaredCaller(value) {
    if (value === undefined || value === null || value === "") return null;
    const raw = String(Array.isArray(value) ? value[0] : value);
    const m = raw.length <= TRACE_CALLERS.maxLength ? /^([a-z][a-z0-9-]{0,40})\/(.+)$/.exec(raw) : null;
    if (!m || !Object.hasOwn(TRACE_CALLERS.callers, m[1]) || !new RegExp(TRACE_CALLERS.versionPattern).test(m[2])) return { name: "unknown", declared: true };
    return { name: m[1], version: m[2], declared: true };
  }
  static callerHeader(headers, name = TRACE_CALLERS.header) {
    if (!headers || typeof headers !== "object") return null;
    const want = name.toLowerCase();
    const key = Object.keys(headers).find((k) => k.toLowerCase() === want);
    return key === undefined ? null : headers[key];
  }
  // who the client says drove the request (X-HAX-Actor): one of the actors in schema/trace-callers.json, or nothing.
  // Like the client, a claim recorded on a trace and never a credential.
  static declaredActor(value) {
    if (value === undefined || value === null || value === "") return null;
    const raw = String(Array.isArray(value) ? value[0] : value).trim().toLowerCase();
    return TRACE_CALLERS.actors.includes(raw) ? raw : null;
  }
  static actorHeader(headers) {
    return MemoryBackend.callerHeader(headers, TRACE_CALLERS.actorHeader);
  }
  // one finished transaction as a spec/06 export line, kept when traceAll is on
  // `upTo`: the events before transaction.after.end fired, which is not in the trace (spec/06, What is recorded)
  exportTrace(tx, upTo) {
    if (!this.traceAll || !tx || !tx.__trace) return;
    const info = tx.__traceInfo || {};
    this.exportedTraces = this.exportedTraces || [];
    this.exportedTraces.push({ format: TRACE_CALLERS.format, trace: tx.id, origin: tx.origin, site: this.site && this.site.id ? String(this.site.id) : null, ...(info.haxcms ? { haxcms: info.haxcms } : {}), ...(info.caller ? { caller: info.caller } : {}), ...(info.actor ? { actor: info.actor } : {}), events: structuredClone(tx.__trace.slice(0, upTo)) });
  }
  trace(kind, fields = {}) {
    const tx = this.currentTx;
    const events = tx && tx.__trace;
    if (!events) return;
    const ev = { seq: events.length, ms: Math.max(0, Date.now() - tx.__traceStart), kind };
    for (const [k, v] of Object.entries(fields)) if (v !== undefined && v !== null) ev[k] = v;
    events.push(ev);
  }
  // before a write to a site-bound store: the scope the storage resolver gave it
  traceResolve(p, id) {
    const s = p.stores[id];
    if (s && SITE_SCOPES.includes(s.scope) && this.currentTx && this.currentTx.__trace) this.trace("resolve", { scope: this.storePlace(p, id).scope });
  }
  // a backend's request layer holds the site write lock for a whole site write request (spec/04); it opens the
  // transaction with lock: { waitedMs } so the trace shows the lock right after the request and its release
  // right before the response
  // where a store lives, relative to its scope's root (spec/04): the scope and path a trace names
  storePlace(p, id) {
    const s = p.stores[id] || { scope: "system", file: `${id}.json` };
    const file = s.file || `${id}.json`;
    if (s.scope === "site") return { scope: "site", path: `_config/data/${p.id}/${file}` };
    if (s.scope === "manifest") return { scope: "site", path: "site.json" };
    if (s.scope === "package") return { scope: "package", path: `data/${file}` };
    if (s.scope === "system") return { scope: "system", path: `systemData/${p.id}/${file}` };
    return { scope: s.scope, path: `${p.id}/${file}` };
  }
  // where a core record lives, relative to the site folder; a host with real files answers its own
  entityPlace(type, record) {
    if (type === "page") return { scope: "site", path: record && typeof record.location === "string" && record.location ? record.location : `pages/${record && record.id}/index.html` };
    if (type === "site") return { scope: "site", path: "site.json" };
    if (type === "file") return { scope: "site", path: `files/${record && (record.name || record.id)}` };
    if (type === "region") return { scope: "site", path: "_config/entities/regions.json" };
    return { scope: this.site ? "siteData" : "system", path: `entities/${type}/${record && record.id}.json` };
  }

  // ---- transactions (spec/06): nested ones join the outer one ----
  // atomic (opt-in): every record, store and site file the transaction wrote is put back if it fails, and no commit is
  // made; the default stays as before (writes that happened stay), which is what the outline editor relies on
  // caller / actor: the X-HAX-Client and X-HAX-Actor values of the request that opened the transaction, when a client sent them (spec/06, Traces)
  async transaction(fn, { bulk = true, origin = "harness", atomic = false, lock = null, statusOf = null, op: opName = null, caller = null, actor = null } = {}) {
    if (this.currentTx) {
      if (atomic && !this.currentTx.atomic) throw new Error(`an atomic transaction cannot join the open non-atomic one (${this.currentTx.origin})`);
      return fn(this.currentTx);
    }
    const tx = { id: `t${this.log.length}-${Date.now()}`, origin, bulk, atomic, operations: [], marks: {} };
    // the trace is not part of the transaction object plugins see: only a trace subscriber is handed it
    if (this.traceWanted()) {
      Object.defineProperty(tx, "__trace", { value: [], enumerable: false });
      Object.defineProperty(tx, "__traceStart", { value: Date.now(), enumerable: false });
      // where the trace came from: the backend that recorded it, which it knows about itself, and the client the
      // request declared, if any (spec/06, Traces)
      const declared = MemoryBackend.declaredCaller(caller);
      const who = MemoryBackend.declaredActor(actor);
      Object.defineProperty(tx, "__traceInfo", { value: { format: TRACE_CALLERS.format, haxcms: { ...this.haxcms }, ...(declared ? { caller: declared } : {}), ...(who ? { actor: who } : {}) }, enumerable: false });
    }
    // the operation a trace names: a plugin operation's id, or the core operation a backend names (op)
    const op = opName || (String(origin).startsWith("operation:") ? String(origin).slice("operation:".length) : undefined);
    const snap = atomic ? { records: structuredClone(this.records), memory: new Map([...this.memory].map(([k, v]) => [k, structuredClone(v)])), revs: new Map(this.revs), managed: new Map(this.managed), files: new Map() } : null;
    Object.defineProperty(tx, "__snap", { value: snap, enumerable: false });
    Object.defineProperty(tx, "__mail", { value: [], enumerable: false });
    this.currentTx = tx;
    const rollBack = async (message, status) => {
      // restored in place: ctx objects made earlier hold references to these
      for (const k of Object.keys(this.records)) delete this.records[k];
      Object.assign(this.records, snap.records);
      for (const [m, from] of [[this.memory, snap.memory], [this.revs, snap.revs], [this.managed, snap.managed]]) { m.clear(); for (const [k, v] of from) m.set(k, v); }
      for (const [full, before] of snap.files) { if (before === null) rmSync(full, { force: true }); else { mkdirSync(dirname(full), { recursive: true }); writeFileSync(full, before); } }
      tx.ok = false; tx.failed = { message, status };
      tx.marks = {}; // marked work (a commit, a reindex) is dropped with the writes
      if (lock) this.trace("lock", { lock: "released", scope: "site" });
      this.trace("response", { op, status });
      const traced = tx.__trace ? tx.__trace.length : 0;
      await this.fire("transaction.after.end", tx, { transaction: tx });
      this.exportTrace(tx, traced);
      const e = new Error(message); e.rolledBack = true; e.status = status; throw e;
    };
    try {
      this.trace("request", { op });
      if (lock) this.trace("lock", { lock: "acquired", scope: "site", waitedMs: Number(lock.waitedMs) || 0 });
      await this.fire("transaction.before.start", tx, { transaction: tx });
      await this.fire("transaction.after.start", tx, { transaction: tx });
      let result;
      try { result = await fn(tx); } catch (e) { if (atomic && !e.rolledBack) return await rollBack(String(e && e.message), e && e.status ? e.status : 500); throw e; }
      if (atomic && result && result.__veto) return await rollBack(result.message, result.status || 409);
      const end = await this.fire("transaction.before.end", tx, { transaction: tx });
      if (atomic && end.veto) return await rollBack(end.veto.message, end.veto.status || 409);
      tx.ok = !end.veto;
      if (lock) this.trace("lock", { lock: "released", scope: "site" });
      // statusOf: a backend whose operation answers the request inside the transaction names the status it sent
      const sent = typeof statusOf === "function" ? Number(statusOf(result)) || undefined : undefined;
      this.trace("response", { op, status: sent || (tx.ok ? 200 : (end.veto && end.veto.status) || 409) });
      const traced = tx.__trace ? tx.__trace.length : 0;
      for (const one of tx.__mail) this.deliverMail(one);
      await this.fire("transaction.after.end", tx, { transaction: tx });
      this.exportTrace(tx, traced);
      return result;
    } finally {
      this.currentTx = null;
    }
  }

  // ---- invoking plugin code in the configured runtime ----
  async invoke(p, kind, name, ctx, args = []) {
    if (this.runtime === "nodejs") {
      if (!p.entry) return { missing: true };
      let fn;
      if (kind === "operation") fn = p.entry.operations && p.entry.operations[name];
      else if (kind === "hook") fn = p.entry.hooks && p.entry.hooks[name];
      else if (kind === "contract") { const [c, op] = name.split("#"); fn = p.entry.contracts && p.entry.contracts[c] && p.entry.contracts[c][op]; }
      else fn = p.entry[name];
      if (!fn) return { missing: true };
      return { value: await fn(ctx, ...args) };
    }
    const storeState = {};
    for (const id of Object.keys(p.stores)) if (p.stores[id].scope !== "package" && (this.site || !SITE_SCOPES.includes(p.stores[id].scope))) storeState[id] = this.readStore(p, id);
    const input = {
      entry: join(p.dir, p.manifest.entry.php), class: studly(p.id), method: kind === "hook" ? camelHook(name) : kind === "contract" ? contractMethod(...name.split("#")) : name, args,
      capabilities: p.manifest.capabilities || [], records: Object.fromEntries([...new Set([...Object.keys(this.records), ...this.plugins.flatMap((x) => Object.keys(x.entities || {}))])].map((t) => [t, this.recordsOf(t)])), listedPages: Object.values(this.records.page || {}).filter((pg) => this.isListed(pg)).map((pg) => pg.id), currentSite: this.site ? this.site.id : null, pluginId: p.id, activePlugins: this.activeList(), operations: this.pluginOperations({}), prompts: this.staticPrompts(), skillsByAudience: { site: this.pluginSkills("site"), system: this.pluginSkills("system") }, managedFiles: Object.fromEntries([...this.managed].map(([k, v]) => [k, v.content])),
      pluginDir: p.dir, packageStores: Object.fromEntries(Object.values(p.stores).filter((s) => s.scope === "package").map((s) => [s.id, s.file])),
      overrides: p.storeOverrides || {},
      // the system engine has no site, so a site-bound store refuses (the same message the reference throws)
      refusedStores: this.site ? {} : Object.fromEntries(Object.values(p.stores).filter((st) => SITE_SCOPES.includes(st.scope)).map((st) => [st.id, `${p.id}: store "${st.id}" (${st.scope} scope): needs a site; this is the system engine`])),
      contractImpls: Object.fromEntries(Object.keys(CORE_CONTRACTS).map((n) => [n, this.plugins.filter((x) => x.status === "active" && implEntry(x.manifest, n) && x.manifest.entry && x.manifest.entry.php).map((x) => ({ plugin: x.id, entry: join(x.dir, x.manifest.entry.php), class: studly(x.id), method: contractMethod(n, CORE_CONTRACTS[n].operations[0]), accepts: implEntry(x.manifest, n).accepts || null, dispatch: CORE_CONTRACTS[n].dispatch || "all" }))])),
      fetch: { egress: (p.manifest.capabilities || []).includes("network:egress") ? this.egressHosts(p, this.callOf(ctx)) : [], fakes: this.fetchFakes || {} },
      exec: { allowed: (p.manifest.capabilities || []).includes("exec:run") ? p.manifest.exec || [] : [], fakes: this.execFakes || {} },
      ctx: { now: this.now, entityType: ctx.entityType, subject: ctx.subject, previous: ctx.previous, settings: ctx.settings, haxcms: ctx.haxcms, plugin: ctx.plugin, site: ctx.site, user: ctx.user, visitor: ctx.visitor || null, transaction: { id: ctx.transaction.id, origin: ctx.transaction.origin, bulk: ctx.transaction.bulk, marks: ctx.transaction.marks }, stores: storeState, enabled: this.plugins.filter((x) => x.status === "active").map((x) => x.id) },
    };
    const out = await this.runPhp(input, p, ctx);
    if (out.missing) return { missing: true };
    if (out.thrown !== undefined) {
      for (const call of out.execCalls || []) this.execCalls.push({ plugin: p.id, ...call });
      for (const l of out.logs || []) this.log.push({ ...l, plugin: p.id });
      throw new Error(out.thrown);
    }
    for (const [path, b64] of Object.entries(out.sitePuts || {})) this.putSiteFile(p, path, b64);
    for (const path of out.siteRemoves || []) this.removeSiteFile(p, path);
    for (const values of out.configSaves || []) await this.saveConfig(p.id, values);

    for (const call of out.execCalls || []) this.execCalls.push({ plugin: p.id, ...call });
    for (const call of out.fetchCalls || []) this.fetchCalls.push({ plugin: p.id, ...call });
    if (out.execError) throw new Error(out.execError);
    for (const l of out.logs || []) this.log.push({ ...l, plugin: p.id });
    ctx.__warnings.push(...(out.warnings || []));
    Object.assign(ctx.transaction.marks, out.transaction && out.transaction.marks ? out.transaction.marks : {});
    return { value: out.result };
  }

  // One PHP call. The bridge sends RPC lines for effects other plugins must see during the call (entity saves and
  // deletes with their hooks and vetoes, store writes, hooks the plugin fires, contracts it calls, transactions);
  // each runs here through the same ctx a Node plugin would use, and the reply goes back on stdin.
  runPhp(input, p, ctx) {
    return new Promise((resolve, reject) => {
      const child = spawn("php", [join(here(), "php/bridge.php")], { stdio: ["pipe", "pipe", "pipe"] });
      let buf = "", final = "", err = "", queue = Promise.resolve();
      const txEnds = [];
      const storeHolds = [];
      const handle = async (msg) => {
        const [a, b, c] = msg.args || [];
        switch (msg.rpc) {
          case "entities.save": return ctx.entities.save(a, b);
          case "entities.saveMany": return ctx.entities.saveMany(a, b);
          case "entities.delete": return ctx.entities.delete(a, b);
          case "entities.shippedBy": return ctx.entities.shippedBy(a, b);
          case "entities.views": return ctx.entities.views();
          case "entities.viewFields": return ctx.entities.viewFields(a);
          case "storage.write": await ctx.storage.write(a, b); return true;
          // a PHP plugin reads its stores from the state it was handed; this only records the read on the trace
          case "storage.read": if (this.currentTx && this.currentTx.__trace && p.stores[a]) this.trace("read", this.storePlace(p, a)); return true;
          // ctx->storage->update in PHP: the engine takes the store's update lock (the same queue a Node plugin's
          // update waits in) and holds it until PHP has read, changed and written the value
          case "storage.lock": {
            if (b === "acquire") {
              let release; const held = new Promise((r) => { release = r; });
              let got; const ready = new Promise((r) => { got = r; });
              const done = this.updateStore(p, a, async (v) => { got(v); await held; return undefined; });
              done.catch(() => {});
              storeHolds.push({ release, done });
              return await Promise.race([ready, done.then(() => null)]);
            }
            const h = storeHolds.pop();
            if (h) { h.release(); await h.done; }
            return true;
          }
          case "hooks.fire": return ctx.hooks.fire(a, b, c || {});
          case "mail.available": return ctx.mail.available();
          case "mail.link": return ctx.mail.link(a);
          case "mail.text": return ctx.mail.text(a, b);
          case "mail.send": return ctx.mail.send(a);
          case "sites.list": return ctx.sites.list();
          case "sites.get": return ctx.sites.get(a);
          case "sites.content": return ctx.sites.content(a, b);
          case "contracts.call": return ctx.contracts.call(a, b, c, msg.args[3] || {});
          case "files.writeManaged": return this.writeManaged(p, a, b);
          // an upload handle from input.files, resolved to the file core saved (PHP reads it with ZipArchive in place)
          case "upload.path": { const path = this.uploads.get(String(a || "")); if (!path) throw new Error("the uploaded file is no longer available"); return path; }
          // ctx->archive->extract: the engine writes the site files, as it does for a Node plugin
          case "archive.extract": return ctx.archive.extract(a, b || {});
          // ctx->archive->read/list on { file }: the engine checks files:read and the path, then PHP reads it in place
          case "archive.file": { const src = this.archiveSource(p, { file: String(a || "") }); return src.path; }
          case "fetch": { const r = await ctx.fetch(a, b || {}); const text = await r.text(); return { status: r.status, headers: Object.fromEntries(r.headers || []), body: text }; }
          case "tx.begin": {
            // open (or join) a transaction and hold it until tx.end
            let release; const held = new Promise((r) => { release = r; });
            let started; const ready = new Promise((r) => { started = r; });
            let failure = null;
            const done = this.transaction(async () => { started(); await held; if (failure) { const e = new Error(failure.message); e.status = failure.status; throw e; } }, { bulk: a && a.bulk !== false, origin: (a && a.origin) || "plugin", atomic: !!(a && a.atomic) });
            done.catch(() => {});
            await Promise.race([ready, done]);
            txEnds.push({ release, done, fail: (m) => { failure = m; } });
            return true;
          }
          case "tx.end": { const t = txEnds.pop(); if (t) { if (a && a.failed) t.fail({ message: a.failed, status: a.status || 500 }); t.release(); try { await t.done; } catch (e) { if (!e.rolledBack) throw e; return { rolledBack: true, error: e.message }; } } return true; }
          default: throw new Error(`unknown rpc ${msg.rpc}`);
        }
      };
      child.stdout.on("data", (chunk) => {
        buf += chunk;
        let i;
        while ((i = buf.indexOf("\n")) >= 0) {
          const line = buf.slice(0, i); buf = buf.slice(i + 1);
          let msg = null; try { msg = JSON.parse(line); } catch { msg = null; }
          if (msg && typeof msg === "object" && msg.rpc) {
            queue = queue.then(async () => {
              let reply;
              try { reply = { result: (await handle(msg)) ?? null }; } catch (e) { reply = { error: String(e && e.message) }; }
              child.stdin.write(JSON.stringify(reply) + "\n");
            });
          } else final += line + "\n";
        }
      });
      child.stderr.on("data", (d) => { err += d; });
      child.stdin.on("error", () => {});
      child.on("error", reject);
      child.on("close", async (code) => {
        await queue;
        final += buf;
        if (code !== 0) return reject(new Error(`php bridge failed: ${err || final}`));
        try { resolve(JSON.parse(final.trim())); } catch (e) { reject(new Error(`php bridge output: ${e.message}: ${final.slice(0, 300)} ${err}`)); }
      });
      child.stdin.write(JSON.stringify(input) + "\n");
    });
  }

  // an upload core saved to disk, for a plugin to read through ctx.archive: the handle goes in input.files as
  // { name, upload, size }, so the file is never handed over as base64 (haxtheweb/issues/3493)
  // (a test may name the handle; core lets the engine choose it)
  registerUpload(path, id = null) {
    if (typeof id !== "string" || id === "") id = `upload-${createHash("sha256").update(`${path}:${this.uploads.size}:${Date.now()}`).digest("hex").slice(0, 16)}`;
    this.uploads.set(id, path);
    return id;
  }
  forgetUpload(id) { this.uploads.delete(id); }

  // ---- contracts: core (or a plugin) calls every active implementer (spec/06, spec/13) ----
  async callContract(name, op, input, { only } = {}) {
    const results = [];
    const def = CORE_CONTRACTS[name] || {};
    if (["chosen", "picked"].includes(def.dispatch) && !only) throw new Error(`${name} calls one implementer the caller picks; choose one of: ${this.contractImplementers(name).map((x) => x.id).join(", ") || "none active"}`);
    if (def.dispatch === "accepts" && !only) {
      const ext = (String((input && input.name) || "").toLowerCase().match(/\.[a-z0-9]+$/) || [""])[0];
      // core answers its own file types itself (import.file `core`), for an upload and a plugin's call alike
      if ((def.core || []).includes(ext)) return [{ plugin: "core", result: await this.coreImportFile(input) }];
      const p = this.plugins.find((x) => x.status === "active" && ((implEntry(x.manifest, name) || {}).accepts || []).includes(ext));
      if (!p) throw new Error(`no active ${name} implementer accepts ${ext || "files without an extension"}`);
      only = p.id;
    }
    // provides: call only the implementers that produce one of the named results asked for (input.provides);
    // none named calls every implementer, like dispatch all
    const wanted = def.dispatch === "provides" && input && Array.isArray(input.provides) && input.provides.length ? input.provides : null;
    for (const p of this.plugins.filter((x) => x.status === "active" && implEntry(x.manifest, name) && (!only || x.id === only) && (!wanted || (implEntry(x.manifest, name).provides || []).some((v) => wanted.includes(v))))) {
      const call = { inputHost: null };
      const ctx = this.makeCtx(p, { subject: input, call });
      // deployment host aliases (HAXiam: iam. sites are served from oer.) are applied to input.url by core, so
      // importers stay deployment-neutral; then egress { input: url } opens that host for this call only
      // a URL without a scheme gets https:// before anything else, so the reachable host is the one meant
      if (input && typeof input.url === "string" && input.url.trim() && !/^[a-z][a-z0-9+.-]*:\/\//i.test(input.url.trim())) input = { ...input, url: `https://${input.url.trim()}` };
      if (input && input.url && (this.urlAliases || []).length) { let u = String(input.url); for (const a of this.urlAliases) u = u.replace(new RegExp(a.from), a.to); input = { ...input, url: u }; }
      try { call.inputHost = input && input.url ? new URL(input.url).hostname : null; } catch { call.inputHost = null; }
      try {
        const r = await this.invoke(p, "contract", `${name}#${op}`, ctx, [input]);
        if (!r.missing) results.push({ plugin: p.id, result: r.value ?? null });
      } catch (e) { this.log.push({ level: "error", plugin: p.id, message: `${name}.${op}: ${e.message}` }); }
      finally { call.inputHost = null; }
    }
    return results;
  }
  // entries written since the last flush go to log.sink implementers (never their own entries, to avoid loops)
  async flushLog() {
    const start = this.flushed || 0;
    this.flushed = this.log.length;
    const sinks = this.plugins.filter((x) => x.status === "active" && implEntry(x.manifest, "log.sink"));
    if (!sinks.length) return;
    // when it was handed over, by the engine's clock (the real one in a backend, fixed in the reference), and where
    // it came from: the system, or the site by its UUID; an entry that names either keeps its own
    const time = new Date(this.now).toISOString();
    const scope = this.site && this.site.id ? `site:${this.site.id}` : "system";
    for (const entry of this.log.slice(start, this.flushed)) for (const sink of sinks) {
      if (entry.plugin === sink.id) continue;
      await this.callContract("log.sink", "write", { time, scope, ...entry }, { only: sink.id });
    }
    this.flushed = this.log.length;
  }

  // ---- operations (spec/13 section 5) ----
  // `client` is who is calling when nobody is signed in: the request's address, as the backend's own limiter sees it
  // `reauth`: the scope of the fresh sign-in check the backend's route layer has just accepted for this caller (it
  // checked the nonce and used it up), or null
  // `visitor`: who the deployment's own sign-in says is using the site, { id, displayName }, or null. It is never read
  // from the request, and it is not a credential: it opens nothing `credentials` does not
  async call(operationId, request = {}, { credentials = "both", client = null, reauth = null, visitor = null } = {}) {
    const p = this.plugins.find((x) => x.ops[operationId]);
    if (!p || p.status !== "active") return { status: 404, body: { error: "not found" } };
    const op = p.ops[operationId];
    // `optional` auth (spec/05): an empty requirement {} next to the others lets anonymous calls through; the
    // handler sees ctx.user = null and applies its own setting-based filter
    // Security: fail closed (spec/05). An operation that declares no requirement, or {} alone, is not open: only
    // x-hax-public opens one. It asks for both credentials, and {} makes an operation optional only next to a real
    // requirement. The validator refuses such a plugin; this holds for one that was loaded without it.
    const declared = op.security.some((req) => req && Object.keys(req).length > 0);
    const optional = declared && op.security.some((req) => req && Object.keys(req).length === 0);
    if (!op.public && !(optional && credentials === "none")) {
      const needsJwt = !declared || op.security.some((req) => "bearerAuth" in req);
      const needsUser = !declared || op.security.some((req) => "userTokenHeader" in req || "siteTokenHeader" in req);
      if (needsJwt && credentials === "none") return { status: 401, body: { error: "unauthorized" } };
      if (needsUser && credentials !== "both") return { status: 401, body: { error: op.security.some((req) => "siteTokenHeader" in req) ? "X-HAXCMS-Site-Token header is required for this endpoint" : USER_TOKEN_REQUIRED } };
    }
    // Security: an operation that names a fresh sign-in check (x-hax-reauth, spec/05) runs only when the backend
    // says this caller has just passed it for exactly that scope; before any hook or plugin code
    if (op.reauth && reauth !== op.reauth) return reauthRefusal(op.reauth);
    // Security: only an operation that asks (x-hax-visitor), of a plugin whose admin was told (visitors:identity),
    // learns who is visiting; one that requires it is refused before any hook or plugin code (spec/05)
    const who = op.visitor && (p.manifest.capabilities || []).includes(VISITOR_CAPABILITY) ? this.visitorOf(visitor, credentials) : null;
    if (op.visitor === "required" && !who) return signInRefusal();
    const answered = (r) => (op.visitor ? { ...r, headers: { ...Object.fromEntries(Object.entries(r.headers || {}).filter(([k]) => k.toLowerCase() !== "cache-control")), ...VISITOR_HEADERS } } : r);
    // anonymous calls are limited per operation and client (spec/05): 60 a minute unless x-hax-rate-limit says otherwise
    if (credentials === "none" && (op.public || optional)) {
      const lim = op.rateLimit && Number(op.rateLimit.requests) > 0 ? op.rateLimit : RATE_DEFAULT;
      const win = RATE_WINDOWS[lim.per] || RATE_WINDOWS.minute;
      const key = `${operationId}|${client || "-"}`;
      const slot = this.rate.get(key);
      if (!slot || this.now - slot.start >= win) this.rate.set(key, { start: this.now, count: 1 });
      else if (slot.count >= Number(lim.requests)) return { status: 429, headers: { "retry-after": String(Math.max(1, Math.ceil((slot.start + win - this.now) / 1000))) }, body: { error: "too many requests" } };
      else slot.count++;
    }
    let req = { params: {}, query: {}, body: {}, headers: {}, files: [], ...request };
    const before = await this.fire("rest.before.request", { method: op.verb.toUpperCase(), path: op.path, operationId, plugin: p.id, ...req });
    if (before.veto) return { status: before.veto.status || 403, body: { error: before.veto.message } };
    req = { ...req, ...before.subject };
    if (op.proxy) {
      const res = await this.proxy(p, op, req);
      const after = await this.fire("rest.after.request", { status: res.status, headers: {}, body: res.body });
      return { ...res, ...after.subject };
    }
    const makeOpCtx = () => { const c = this.makeCtx(p, { request: req }); if (credentials === "none") c.user = null; c.visitor = who; return c; }; // no credentials, no user, even on a public route
    let ctx = op.atomic ? null : makeOpCtx();
    try {
      // x-hax-transaction: atomic wraps the whole operation; a veto it returns or a throw rolls everything back
      const r = op.atomic
        ? await this.transaction(async () => { ctx = makeOpCtx(); const out = await this.invoke(p, "operation", operationId, ctx, [req]); return out.value && out.value.__veto ? out.value : out; }, { bulk: true, atomic: true, origin: `operation:${operationId}`, caller: MemoryBackend.callerHeader(req.headers), actor: MemoryBackend.actorHeader(req.headers) })
        : await this.invoke(p, "operation", operationId, ctx, [req]);
      if (r.missing) return { status: 501, body: { error: `operation ${operationId} is not implemented in ${this.runtime}` } };
      const v = r.value;
      // a response envelope has a numeric status and only status/headers/body keys (spec/13); anything else is a body,
      // so a record with its own status and body fields (a comment: status "pending") is not mistaken for one
      const envelope = v && typeof v === "object" && !Array.isArray(v) && Number.isInteger(v.status) && Object.keys(v).every((k) => ["status", "headers", "body"].includes(k));
      const res = envelope ? v : { status: 200, body: v };
      if (Buffer.isBuffer(res.body)) res.body = res.body.toString("utf8");
      const after = await this.fire("rest.after.request", { status: res.status, headers: res.headers || {}, body: res.body });
      return answered({ ...res, ...after.subject, warnings: ctx.__warnings });
    } catch (e) {
      this.log.push({ level: "error", plugin: p.id, message: String(e && e.message) });
      // a rolled-back atomic operation: a veto keeps its status and message, anything else stays a generic 500
      if (e && e.rolledBack && e.status && e.status !== 500) return { status: e.status, body: { error: e.message, rolledBack: true } };
      return { status: 500, body: { error: "internal error", ...(e && e.rolledBack ? { rolledBack: true } : {}) } };
    }
  }

  // ---- hooks (spec/13 section 6) ----
  lineage(entity) { const out = []; let e = entity; while (e) { out.unshift(e); e = this.entityParents[e]; } return out; } // parent first
  subscribers(name, { entity, subject, previous, only, includeInactive, configOf } = {}) {
    const out = [];
    const lineage = entity ? this.lineage(entity) : [];
    this.plugins.forEach((p, order) => {
      if (only && p.id !== only) return;
      const ownConfig = name.startsWith("config.") && configOf === p.id && p.status === "inactive";
      if (!(p.status === "active" || ownConfig || (includeInactive && p.status === "inactive") || (includeInactive && p.status === "enabled"))) return;
      for (const sub of p.manifest.hooks || []) {
        // a subscription limited to some scopes runs only in an engine of one of them (spec/06, Scopes)
        if (sub.scopes && !sub.scopes.includes(this.scopeName())) continue;
        let depthMatch = 0;
        let matches = false;
        const entityOk = (list) => { if (!list || !entity) return true; const i = lineage.findIndex((t) => list.includes(t)); depthMatch = i; return i >= 0; };
        if (sub.name === name) matches = entityOk(sub.entities);
        else {
          const c = this.hookContract(sub.name);
          if (c && c.aliasOf) matches = c.aliasOf.some((a) => a.hook === name && entityOk(a.entities) && (!a.changed || a.changed.some((path) => JSON.stringify(getPath(subject, path)) !== JSON.stringify(getPath(previous, path)))));
        }
        if (matches && name.startsWith("config.")) {
          const scope = sub.config || [p.id];
          matches = scope.includes("*") || scope.includes(configOf);
        }
        if (matches) out.push({ p, sub, order, depth: depthMatch });
      }
    });
    // named stages first (contracts that define them, such as render.after), then priority, then the cascade
    const stages = (this.hookContract(name) || {}).stages || [];
    const stageOf = (x) => (stages.length ? Math.max(0, stages.indexOf(x.sub.stage || stages[0])) : 0);
    return out.sort((a, b) => a.depth - b.depth || stageOf(a) - stageOf(b) || (b.sub.priority || 0) - (a.sub.priority || 0) || a.order - b.order);
  }

  requiredFieldsFor(entity) {
    for (const t of this.lineage(entity).reverse()) for (const p of this.plugins) if (p.entities[t] && p.entities[t].requiredFields) return p.entities[t].requiredFields;
    return null;
  }

  async fire(name, subject, opts = {}) {
    let current = structuredClone(subject);
    const warnings = [];
    // a trace event for this hook: which plugins ran and how it ended (spec/06, Traces); transaction.after.end
    // is the delivery, not part of the trace
    const traced = name !== "transaction.after.end" && this.currentTx && this.currentTx.__trace;
    const ran = [];
    let traceResult = "ok";
    const traceEnd = () => {
      if (!traced) return;
      const entityId = opts.entity && current && typeof current === "object" && current.id !== undefined ? String(current.id) : undefined;
      if (warnings.length && traceResult === "ok") traceResult = "warn";
      this.trace("hook", { hook: name, result: traceResult, plugins: ran.slice(), entity: opts.entity, id: entityId });
    };
    // only a core or system subscriber that asked for it is handed the trace
    const fullTrace = name === "transaction.after.end" && subject && subject.__trace ? subject.__trace : null;
    const traceInfo = fullTrace && subject.__traceInfo ? subject.__traceInfo : null;
    const setBy = {}; // top-level field -> plugin that last set it
    const phase = (this.hookContract(name) || {}).phase || (name.includes(".after") || name.endsWith(".after") ? "after" : "before");
    for (const { p, sub } of this.subscribers(name, { ...opts, subject })) {
      // no re-entry (spec/06): a subscriber already running this hook further up the stack is skipped for the nested
      // event (changelog saving a page from git.after.commit makes git commit and fire git.after.commit again)
      const key = `${p.id}\u0000${sub.name}`;
      this.running = this.running || new Set();
      if (this.running.has(key)) { this.log.push({ level: "info", plugin: p.id, message: `${sub.name}: not re-entered while it is already running` }); continue; }
      this.running.add(key);
      const handed = structuredClone(current);
      // a subscriber with a traceSetting gets the trace only while that setting is on, whatever else asked for one
      if (fullTrace && sub.trace === true && p.tier !== "site" && (!sub.traceSetting || (p.settings || {})[sub.traceSetting] === true) && handed && typeof handed === "object") {
        handed.trace = structuredClone(fullTrace);
        if (traceInfo) handed.traceInfo = structuredClone(traceInfo);
      }
      const ctx = this.makeCtx(p, { subject: handed, previous: opts.previous, transaction: opts.transaction, entityType: opts.entity });
      try {
        const limit = sub.timeout || this.hookTimeout;
        const r = await withTimeout(this.invoke(p, "hook", sub.name, ctx), limit, `${p.id} ${sub.name}`);
        warnings.push(...ctx.__warnings.map((w) => ({ ...w, plugin: p.id })));
        if (r.missing) continue;
        ran.push(p.id);
        let v = r.value;
        if (v && v.__veto) {
          if (phase === "after") { this.log.push({ level: "warn", plugin: p.id, message: `${sub.name}: after hooks cannot veto; ignored` }); continue; }
          traceResult = "veto";
          traceEnd();
          return { subject: current, veto: { message: v.message, status: v.status || 409, plugin: p.id }, warnings, transaction: opts.transaction };
        }
        if (v && v.__respond !== undefined) { traceEnd(); return { subject: current, respond: v.__respond, ...(v.__status === 503 ? { status: 503 } : {}), warnings }; }
        if (fullTrace && v && typeof v === "object" && ("trace" in v || "traceInfo" in v)) { v = { ...v }; delete v.trace; delete v.traceInfo; }
        if (v !== undefined && v !== null) {
          const req = opts.entity && name.startsWith("entity.") ? this.requiredFieldsFor(opts.entity) : null;
          if (req && typeof v === "object" && req.some((f) => !(f in v))) { this.log.push({ level: "warn", plugin: p.id, message: `${sub.name}: returned ${opts.entity} is missing required fields; discarded` }); continue; }
          // core's own check of what one subscriber returned, with that plugin's id (spec/06 core checks): it answers
          // the value to keep, or null to discard this subscriber's change
          if (typeof opts.check === "function") {
            v = opts.check(v, p.id, structuredClone(current));
            if (v === undefined || v === null) { this.log.push({ level: "warn", plugin: p.id, message: `${sub.name}: core refused what ${p.id} returned` }); continue; }
          }
          if (v && typeof v === "object" && current && typeof current === "object" && !Array.isArray(v)) {
            for (const k of Object.keys(v)) {
              if (JSON.stringify(v[k]) !== JSON.stringify(current[k])) {
                if (setBy[k] && setBy[k] !== p.id && !buildsOn(name, k, current[k], v[k])) this.log.push({ level: "warn", plugin: p.id, message: `${sub.name}: ${p.id} overwrote "${k}" set by ${setBy[k]}` });
                setBy[k] = p.id;
              }
            }
          }
          current = v;
        }
      } catch (e) {
        this.log.push({ level: "error", plugin: p.id, message: `${sub.name}: ${e && e.message}` });
        if (opts.strict) throw e;
      } finally {
        this.running.delete(key);
      }
    }
    traceEnd();
    return { subject: current, warnings, transaction: opts.transaction };
  }

  // ---- render pipeline (spec/06): the same stages run for live pages and static publish ----
  // mode: dynamic (served by the server), preview (the editor's preview) or publish (static output); spec/06
  async render(page, { theme = "clean-one", mode = "dynamic" } = {}) {
    this.requireSite("rendering");
    // cacheable: a plugin whose output differs per visitor sets it to false, so caches skip the page (spec/06)
    const ctx0 = { site: { id: this.site.id, name: this.site.name }, page, theme, mode, cacheable: true, head: [], content: page.content || "", body: { start: [], end: [] }, html: null };
    const before = await this.fire("render.before", ctx0);
    if (before.respond !== undefined) return { html: before.respond, cached: true, ...(before.status ? { status: before.status } : {}) };
    let c = before.subject;
    c.head.push(await this.describe(page, mode));
    for (const stage of ["render.before.head", "render.after.head", "render.before.content", "render.after.content", "render.before.body", "render.after.body"]) c = (await this.fire(stage, c)).subject;
    c.html = `<!doctype html><html><head>${c.head.join("")}</head><body>${c.body.start.join("")}<main>${c.content}</main>${c.body.end.join("")}</body></html>`;
    c = (await this.fire("render.after", c)).subject;
    return { html: c.html, cached: false };
  }

  // the site's machine-readable description (spec/06 describe.*): core's schema.org graph, which plugins may extend,
  // written into the head as JSON a hook cannot break out of. A public site says it is free to read; a plugin that
  // sells something adds its own Offers, or changes that one
  async describe(page, mode) {
    const url = `https://${this.site.name}.example/`;
    const priv = !!(this.site.private);
    const webSite = { "@type": "WebSite", "@id": `${url}#website`, url, name: this.site.name };
    if (!priv) {
      webSite.isAccessibleForFree = true;
      webSite.offers = { "@type": "Offer", price: "0", priceCurrency: "USD", availability: "https://schema.org/InStock", url, description: "Free to read; no account or payment needed." };
    }
    const graph = [webSite];
    if (page) graph.push({ "@type": "WebPage", "@id": `${url}${page.slug || page.id}#webpage`, url: `${url}${page.slug || page.id}`, isPartOf: { "@id": webSite["@id"] } });
    const subject = { siteId: this.site.id, page: page ? { id: page.id, slug: page.slug || null } : null, mode, private: priv, graph };
    const out = (await this.fire("describe.before", subject)).subject;
    // core keeps a changed graph only while it is still a list of typed nodes
    const ok = out && Array.isArray(out.graph) && out.graph.every((n) => n && typeof n === "object" && !Array.isArray(n) && typeof n["@type"] === "string");
    if (!ok) this.log.push({ level: "warn", plugin: "core", message: "describe.before: a hook returned a graph that is not a list of typed nodes; core's graph is used" });
    const final = { ...subject, graph: ok ? out.graph : graph };
    await this.fire("describe.after", final);
    const json = JSON.stringify({ "@context": "https://schema.org", "@graph": final.graph }).replace(/</g, "\\u003c");
    return `<script type="application/ld+json">${json}</script>`;
  }
}
