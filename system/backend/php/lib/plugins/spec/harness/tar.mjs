// The gzipped tar half of ctx.archive (spec/13), beside the zip reader in memory-backend.mjs. A Moodle course backup
// (.mbz) and most Unix downloads are one of these. A tar has no directory of what it holds, so it is read from start to
// end once, a part at a time: nothing larger than one part, and what the caller asked for, is ever in memory. The
// limits are the zip reader's, with two for the whole stream, since a tar's entries are compressed together. Mirrored in
// haxcms-php (HAXCMSPluginEngine, tar*).
import { createGunzip } from "node:zlib";

const BLOCK = 512;
// what is read of the file at a time; gzip can make at most about 1000 times as much of it
const STEP = 16 * 1024;
// everything a tar expands to, whether asked for or passed over
export const TAR_MAX_BYTES = 4 * 1024 * 1024 * 1024;
const RATIO_FLOOR = 1024 * 1024;
// a long name or a pax header is a few hundred bytes
const MAX_META = 64 * 1024;

export const isGzip = (r) => { const h = r.read(0, 2); return h.length === 2 && h[0] === 0x1f && h[1] === 0x8b; };

const ascii = (b, from, to) => { let end = from; while (end < to && b[end] !== 0) end++; return b.toString("utf8", from, end); };
/** A size field: octal text, or binary when its first bit is set (a file of 8 GB or more); -1 when it is neither. */
const sizeOf = (b) => {
  if (b[124] & 0x80) { let n = b[124] & 0x7f; for (let i = 125; i < 136; i++) n = n * 256 + b[i]; return Number.isSafeInteger(n) ? n : -1; }
  const s = ascii(b, 124, 136).trim();
  return s === "" ? 0 : /^[0-7]+$/.test(s) ? parseInt(s, 8) : -1;
};
/** A header block as { name, type, size }, null for the empty block that ends a tar, false for what is no header. */
const readHeader = (b) => {
  let sum = 0;
  let empty = true;
  for (let i = 0; i < BLOCK; i++) { if (b[i] !== 0) empty = false; sum += i >= 148 && i < 156 ? 32 : b[i]; }
  if (empty) return null;
  const stated = ascii(b, 148, 156).trim();
  const size = sizeOf(b);
  if (!/^[0-7]+$/.test(stated) || parseInt(stated, 8) !== sum || size < 0) return false;
  // a POSIX header keeps the start of a long path apart; GNU's uses those bytes for something else
  const prefix = b.toString("latin1", 257, 263) === "ustar\0" ? ascii(b, 345, 500) : "";
  const name = ascii(b, 0, 100);
  return { name: prefix === "" ? name : `${prefix}/${name}`, type: b[156] === 0 ? "0" : String.fromCharCode(b[156]), size };
};
/** A pax header's records, "<length> <key>=<value>\n" each, as { key: value }. */
const readPax = (b) => {
  const out = Object.create(null);
  let i = 0;
  while (i < b.length) {
    const sp = b.indexOf(32, i);
    const len = sp < 0 ? 0 : Number(b.toString("latin1", i, sp));
    if (!Number.isInteger(len) || len <= sp - i || i + len > b.length) break;
    const rec = b.toString("utf8", sp + 1, i + len - 1);
    const eq = rec.indexOf("=");
    if (eq > 0) out[rec.slice(0, eq)] = rec.slice(eq + 1);
    i += len;
  }
  return out;
};

/**
 * Reads a gzipped tar once. `entry({ name, size })` is called for each regular file, in order, and answers a function
 * to be given its bytes a part at a time and then `null` at its end, or nothing to pass it over; `stop()` true ends the
 * reading early. Folders, links and devices are passed over. A leading "./" is left off a name, and a name met a second
 * time is passed over.
 *
 * @param {{ size: number, read: Function }} r  Random access to the file.
 */
export async function scanTarGz(r, entry, { maxEntries, maxRatio, stop = () => false }) {
  const gz = createGunzip();
  let failure = null;
  let total = 0;
  let ended = false; // the tar's own end was met; the gzip is still read to its end, so damage there is an error
  let stopped = false; // the caller has what it wants
  let block = Buffer.alloc(0);
  let left = 0; // bytes of the current entry still to come
  let pad = 0;
  let sink = null;
  let meta = null; // { type, parts } while a long name or a pax header is read
  let next = {}; // what those say about the entry after them
  let count = 0;
  const seen = new Set();
  const finish = () => {
    if (meta) {
      const data = Buffer.concat(meta.parts);
      if (meta.type === "L") next.name = ascii(data, 0, data.length);
      else { const p = readPax(data); if (p.path !== undefined) next.name = p.path; if (/^\d{1,15}$/.test(p.size ?? "")) next.size = Number(p.size); }
      meta = null;
    } else if (sink) sink(null);
    sink = null;
    if (stop()) stopped = true;
  };
  const header = (b) => {
    const h = readHeader(b);
    if (h === null) { ended = true; return; }
    if (h === false) throw new Error(count ? "corrupt tar archive" : "not a tar archive");
    if (++count > maxEntries) throw new Error(`tar archive has more than ${maxEntries} entries`);
    const special = h.type === "L" || h.type === "x";
    const size = !special && next.size !== undefined ? next.size : h.size;
    left = size;
    pad = (BLOCK - (size % BLOCK)) % BLOCK;
    if (special) {
      if (size > MAX_META) throw new Error("corrupt tar archive");
      meta = { type: h.type, parts: [] };
    } else {
      const name = String(next.name ?? h.name).replace(/^(?:\.\/)+/, "");
      if (h.type !== "g" && h.type !== "K") next = {};
      if ((h.type === "0" || h.type === "7") && name !== "" && !name.endsWith("/") && !seen.has(name)) { seen.add(name); sink = entry({ name, size }) || null; }
    }
    if (left === 0) finish();
  };
  const take = (chunk) => {
    let i = 0;
    while (i < chunk.length && !ended && !stopped) {
      if (left > 0) {
        const n = Math.min(left, chunk.length - i);
        const part = chunk.subarray(i, i + n);
        if (meta) meta.parts.push(Buffer.from(part)); else if (sink) sink(part);
        left -= n;
        i += n;
        if (left === 0) finish();
      } else if (pad > 0) { const n = Math.min(pad, chunk.length - i); pad -= n; i += n; } else {
        const n = Math.min(BLOCK - block.length, chunk.length - i);
        block = block.length ? Buffer.concat([block, chunk.subarray(i, i + n)]) : Buffer.from(chunk.subarray(i, i + n));
        i += n;
        if (block.length === BLOCK) { const b = block; block = Buffer.alloc(0); header(b); }
      }
    }
  };
  gz.on("data", (chunk) => {
    if (failure || stopped) return;
    try {
      total += chunk.length;
      if (total > TAR_MAX_BYTES) throw new Error(`tar archive expands beyond ${TAR_MAX_BYTES} bytes`);
      if (total > RATIO_FLOOR && total > r.size * maxRatio) throw new Error(`tar archive expands more than ${maxRatio} times; refused as a zip bomb`);
      take(chunk);
    } catch (e) { failure = e; }
  });
  const over = new Promise((ok) => {
    gz.on("end", ok);
    gz.on("close", ok);
    gz.on("error", () => { if (!failure && !stopped) failure = new Error("the gzip archive is damaged or cut short"); ok(); });
  });
  for (let at = 0; at < r.size && !failure && !stopped && !gz.readableEnded; at += STEP) await Promise.race([over, new Promise((ok) => { gz.write(r.read(at, STEP), () => ok()); })]);
  if (!failure && !stopped) { gz.end(); await over; }
  gz.destroy();
  if (failure) throw failure;
  if (!ended && !stopped && (left > 0 || block.length > 0 || count === 0)) throw new Error(count === 0 ? "not a tar archive" : "the tar archive ends early");
}
