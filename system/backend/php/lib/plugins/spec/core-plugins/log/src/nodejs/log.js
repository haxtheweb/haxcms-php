// Log logic (Node), kept apart from the entry so it can be compared call for call with src/php/Plugin.php.
// Pure functions: entries in, plain data out. The entry does the storage.

export const LEVELS = ["info", "warn", "error"];
const RANK = { info: 0, warn: 1, error: 2 };
export const FORMATS = { json: "application/json", csv: "text/csv; charset=utf-8", ndjson: "application/x-ndjson", txt: "text/plain; charset=utf-8" };
export const PAGE_SIZE = 50;
export const PAGE_SIZES = [25, 50, 100, 200];
const MESSAGE_MAX = 2000;

/** The stored log, whatever was there before: { next, items }. */
export function normalize(stored) {
  const items = stored && Array.isArray(stored.items) ? stored.items : [];
  const last = items.length ? Number(items[items.length - 1].id) || 0 : 0;
  const next = stored && Number.isInteger(stored.next) && stored.next > last ? stored.next : last + 1;
  return { next, items };
}

/** How many entries to keep. */
export function keep(settings) {
  return Math.max(1, Math.floor(Number(settings.maxEntries)) || 2000);
}

/** Whether an entry at this level is kept under the level setting. */
export function kept(settings, level) {
  return (RANK[level] ?? 0) >= (RANK[settings.level] ?? RANK.warn);
}

/** The stored log with one entry added and the oldest dropped beyond maxEntries. */
export function append(stored, entry, settings) {
  const log = normalize(stored);
  const level = LEVELS.includes(entry.level) ? entry.level : "info";
  log.items.push({
    id: log.next,
    time: entry.time ?? null,
    level,
    plugin: entry.plugin ? String(entry.plugin) : "core",
    scope: entry.scope ? String(entry.scope) : "system",
    message: String(entry.message ?? "").slice(0, MESSAGE_MAX),
  });
  return { next: log.next + 1, items: log.items.slice(-keep(settings)) };
}

/** Filters from a query or a body: { plugin, level, q }, with unknown or empty values left out. */
export function filtersFrom(src) {
  const f = {};
  if (src && typeof src.plugin === "string" && src.plugin !== "") f.plugin = src.plugin;
  if (src && LEVELS.includes(src.level)) f.level = src.level;
  if (src && typeof src.q === "string" && src.q.trim() !== "") f.q = src.q.trim().slice(0, 200);
  return f;
}

/** The entries matching the filters, newest first. */
export function matching(items, f) {
  const q = f.q ? f.q.toLowerCase() : null;
  return items
    .filter((e) => (!f.plugin || e.plugin === f.plugin) && (!f.level || (RANK[e.level] ?? 0) >= RANK[f.level]) && (!q || String(e.message).toLowerCase().includes(q)))
    .reverse();
}

/** One page of the matching entries: a page past the end shows the last page, so a delete never strands the view. */
export function page(items, query) {
  const f = filtersFrom(query);
  const all = matching(items, f);
  const pageSize = Math.min(200, Math.max(1, Math.floor(Number(query.pageSize)) || PAGE_SIZE));
  const pages = Math.max(1, Math.ceil(all.length / pageSize));
  const p = Math.min(pages, Math.max(1, Math.floor(Number(query.page)) || 1));
  return { filters: f, items: all.slice((p - 1) * pageSize, p * pageSize), total: all.length, page: p, pageSize };
}

/** What a delete request removes: { keepItems, removed } or { error }. */
export function remove(items, body) {
  const b = body || {};
  if (b.all === true) return { keepItems: [], removed: items.length };
  if (Array.isArray(b.ids) && b.ids.length) {
    const ids = new Set(b.ids.map((x) => Number(x)));
    const keepItems = items.filter((e) => !ids.has(Number(e.id)));
    return { keepItems, removed: items.length - keepItems.length };
  }
  if (b.filters && typeof b.filters === "object") {
    const f = filtersFrom(b.filters);
    if (!Object.keys(f).length) return { error: "filters named nothing to match; send all: true to delete everything" };
    const gone = new Set(matching(items, f).map((e) => e.id));
    const keepItems = items.filter((e) => !gone.has(e.id));
    return { keepItems, removed: items.length - keepItems.length };
  }
  return { error: "name the entries to delete: ids, filters, or all: true" };
}

// A spreadsheet runs a cell that starts with = + - @ (or a tab or carriage return) as a formula, so those cells are
// prefixed with an apostrophe in CSV exports; every cell is quoted.
function csvCell(v) {
  let s = v === null || v === undefined ? "" : String(v);
  if (/^[=+\-@\t\r]/.test(s)) s = "'" + s;
  return '"' + s.replace(/"/g, '""') + '"';
}

const COLUMNS = ["id", "time", "level", "plugin", "scope", "message"];

/** The export file for these entries: { body, type, ext }, or null for an unknown format. */
export function render(entries, format) {
  if (!FORMATS[format]) return null;
  let body;
  if (format === "json") body = JSON.stringify(entries, null, 2) + "\n";
  else if (format === "ndjson") body = entries.map((e) => JSON.stringify(e) + "\n").join("");
  else if (format === "csv") body = [COLUMNS, ...entries.map((e) => COLUMNS.map((c) => e[c]))].map((row) => row.map(csvCell).join(",") + "\r\n").join("");
  else body = entries.map((e) => `${e.time ?? "-"} [${e.level}] ${e.plugin} (${e.scope}): ${String(e.message).replace(/\r?\n/g, " ")}\n`).join("");
  return { body, type: FORMATS[format], ext: format };
}

/** The date part of a time in milliseconds, for file names. */
export function day(ms) {
  return new Date(Number(ms) || 0).toISOString().slice(0, 10);
}

/** The screen document (schema/admin-screen.schema.json) for one query. */
export function screen(stored, query) {
  const log = normalize(stored);
  const view = page(log.items, query || {});
  const count = (lvl) => log.items.filter((e) => e.level === lvl).length;
  const plugins = [...new Set(log.items.map((e) => e.plugin))].sort();
  const values = { level: view.filters.level || "", plugin: view.filters.plugin || "", q: view.filters.q || "" };
  return {
    title: "Log",
    description: "Server-side warnings and errors from HAXcms and its plugins, newest first.",
    query: { ...values, page: view.page, pageSize: view.pageSize },
    blocks: [
      { type: "stats", items: [{ label: "Entries", value: log.items.length }, { label: "Errors", value: count("error"), level: "error" }, { label: "Warnings", value: count("warn"), level: "warning" }] },
      {
        type: "filters",
        fields: [
          { property: "level", title: "Lowest level", inputMethod: "select", options: { "": "Any", info: "Info", warn: "Warnings", error: "Errors" } },
          { property: "plugin", title: "From", inputMethod: "select", options: Object.fromEntries([["", "Anything"], ...plugins.map((p) => [p, p])]) },
          { property: "q", title: "Message contains", inputMethod: "textfield" },
        ],
        values,
      },
      {
        type: "actions",
        items: [
          { id: "export", label: "Export", icon: "icons:file-download", operation: "logExport", filters: true, download: { param: "format", formats: [{ value: "csv", label: "CSV" }, { value: "json", label: "JSON" }, { value: "ndjson", label: "NDJSON" }, { value: "txt", label: "Text" }] } },
          { id: "delete-selected", label: "Delete selected", icon: "icons:delete", variant: "danger", operation: "logDelete", selection: "required", confirm: "Delete the selected entries? This cannot be undone." },
          { id: "delete-matching", label: "Delete matching", icon: "icons:delete-sweep", variant: "danger", operation: "logDelete", filters: true, confirm: "Delete every entry matching the filters? This cannot be undone." },
          { id: "delete-all", label: "Delete all", icon: "icons:delete-forever", variant: "danger", operation: "logDelete", body: { all: true }, confirm: "Delete the whole log? This cannot be undone." },
        ],
      },
      {
        type: "table",
        caption: "Log entries",
        columns: [
          { key: "time", label: "Time", kind: "time" },
          { key: "level", label: "Level", kind: "level" },
          { key: "plugin", label: "From" },
          { key: "message", label: "Message", kind: "code" },
        ],
        rows: view.items.map((e) => ({ id: e.id, time: e.time ?? null, level: e.level, plugin: e.plugin, message: e.message })),
        rowKey: "id",
        select: true,
        empty: Object.keys(view.filters).length ? "No entries match these filters." : "Nothing has been logged.",
        paging: { page: view.page, pageSize: view.pageSize, total: view.total, pageSizes: PAGE_SIZES },
      },
    ],
  };
}
