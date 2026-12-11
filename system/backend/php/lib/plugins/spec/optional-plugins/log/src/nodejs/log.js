// Log logic (Node), kept apart from the entry so it can be compared call for call with src/php/Plugin.php.
// Pure functions: entries in, plain data out. The entry does the storage.

export const LEVELS = ["info", "warn", "error"];
const RANK = { info: 0, warn: 1, error: 2 };
export const FORMATS = { json: "application/json", csv: "text/csv; charset=utf-8", ndjson: "application/x-ndjson", txt: "text/plain; charset=utf-8" };
export const PAGE_SIZE = 50;
export const PAGE_SIZES = [25, 50, 100, 200];
const MESSAGE_MAX = 2000;
// trace mode (spec/13 7b): what a trace row can be filtered on, and how many transactions are kept by default
export const TRACE_FLAGS = ["veto", "refused"];
const TRACES_DEFAULT = 200;
// the trace export line's format (spec/06, Format; schema/trace-callers.json)
const TRACE_FORMAT = 1;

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

/**
 * The screen document (schema/admin-screen.schema.json) for one query. With trace mode on, or traces kept from when
 * it was, a Show filter switches between the entries and the traces; without either the screen is the entries alone.
 */
export function screen(stored, query, traces = null, tracesOn = false) {
  const q = query || {};
  const kept = normalize(traces).items;
  const switchable = tracesOn === true || kept.length > 0;
  if (switchable && q.view === "traces") return tracesScreen(kept, q, tracesOn === true);
  return entriesScreen(stored, q, switchable);
}

// the Show filter, first in the filters when the screen can switch
const VIEW_FIELD = { property: "view", title: "Show", inputMethod: "select", options: { entries: "Entries", traces: "Traces" } };

function entriesScreen(stored, query, switchable) {
  const log = normalize(stored);
  const view = page(log.items, query || {});
  const count = (lvl) => log.items.filter((e) => e.level === lvl).length;
  const plugins = [...new Set(log.items.map((e) => e.plugin))].sort();
  const values = { ...(switchable ? { view: "entries" } : {}), level: view.filters.level || "", plugin: view.filters.plugin || "", q: view.filters.q || "" };
  return {
    title: "Log",
    description: "Server-side warnings and errors from HAXcms and its plugins, newest first.",
    query: { ...values, page: view.page, pageSize: view.pageSize },
    blocks: [
      { type: "stats", items: [{ label: "Entries", value: log.items.length }, { label: "Errors", value: count("error"), level: "error" }, { label: "Warnings", value: count("warn"), level: "warning" }] },
      {
        type: "filters",
        fields: [
          ...(switchable ? [VIEW_FIELD] : []),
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

// ---- trace mode (spec/13 7b; spec/06, Traces) ----
// One record per transaction core handed over with its trace. Core has already kept everything private out of the
// events (no bodies, header values, tokens, secret settings, content, user names or absolute paths; sites by UUID),
// so the record holds the events as they came, plus a few fields the screen filters and sorts on.

/** How many traces to keep. */
export function keepTraces(settings) {
  return Math.max(1, Math.floor(Number(settings.maxTraces)) || TRACES_DEFAULT);
}

/**
 * Where a trace came from (spec/06, Traces): the backend core says recorded it and the client the request declared,
 * from the traceInfo core hands a trace subscriber, and who the request said drove it (agent or human). Only the
 * known fields are kept, as plain strings.
 */
export function traceSource(info) {
  const i = info && typeof info === "object" ? info : {};
  const h = i.haxcms && typeof i.haxcms === "object" ? i.haxcms : null;
  const c = i.caller && typeof i.caller === "object" ? i.caller : null;
  const str = (v) => (typeof v === "string" && v !== "" ? v : null);
  return {
    haxcms: h ? { version: str(h.version), runtime: str(h.runtime), target: str(h.target) } : null,
    caller: c && str(c.name) ? { name: str(c.name), ...(str(c.version) ? { version: str(c.version) } : {}), declared: true } : null,
    actor: i.actor === "agent" || i.actor === "human" ? i.actor : null,
  };
}

/** One line for the screen: the backend, its version and target, the declared client and who drove it, if known. */
export function generatedBy(t) {
  const h = t && t.haxcms;
  const c = t && t.caller;
  const backend = h ? [h.runtime, h.version].filter((x) => x).join(" ") + (h.target ? ` (${h.target})` : "") : "";
  const via = c ? `via ${c.name === "unknown" ? "an unknown client" : [c.name, c.version].filter((x) => x).join(" ")}` : "";
  const by = t && t.actor === "agent" ? "by an agent" : t && t.actor === "human" ? "by a person" : "";
  return [backend, via, by].filter((x) => x).join(", ");
}

/** The record kept for one transaction: its id, where it came from, what it did and how it ended, and its events. */
export function traceRecord(subject, events, site, time) {
  const s = subject || {};
  const list = Array.isArray(events) ? events : [];
  const request = list.find((e) => e && e.kind === "request");
  const response = [...list].reverse().find((e) => e && e.kind === "response");
  const op = (request && request.op) || (response && response.op) || null;
  return {
    time: time ?? null,
    trace: s.id === undefined || s.id === null ? null : String(s.id),
    origin: s.origin === undefined || s.origin === null ? null : String(s.origin),
    op: op === null ? null : String(op),
    site: site ?? null,
    ...traceSource(s.traceInfo),
    status: response && Number.isInteger(response.status) ? response.status : null,
    durationMs: list.reduce((n, e) => (e && Number.isFinite(e.ms) && e.ms > n ? e.ms : n), 0),
    veto: list.some((e) => e && e.result === "veto"),
    refused: list.some((e) => e && e.result === "refused"),
    events: list,
  };
}

/** The stored traces with one more, the oldest dropped beyond maxTraces. */
export function appendTrace(stored, record, settings) {
  const t = normalize(stored);
  t.items.push({ id: t.next, ...record });
  return { next: t.next + 1, items: t.items.slice(-keepTraces(settings)) };
}

/** Trace filters from a query or a body: { op, flag }, with unknown or empty values left out. */
export function traceFiltersFrom(src) {
  const f = {};
  if (src && typeof src.op === "string" && src.op !== "") f.op = src.op;
  if (src && TRACE_FLAGS.includes(src.flag)) f.flag = src.flag;
  return f;
}

/** The traces matching the filters, newest first. */
export function matchingTraces(items, f) {
  return items.filter((t) => (!f.op || t.op === f.op) && (!f.flag || t[f.flag] === true)).reverse();
}

/** One page of the matching traces, the same way page() pages entries. */
export function tracePage(items, query) {
  const f = traceFiltersFrom(query);
  const all = matchingTraces(items, f);
  const pageSize = Math.min(200, Math.max(1, Math.floor(Number(query.pageSize)) || PAGE_SIZE));
  const pages = Math.max(1, Math.ceil(all.length / pageSize));
  const p = Math.min(pages, Math.max(1, Math.floor(Number(query.page)) || 1));
  return { filters: f, items: all.slice((p - 1) * pageSize, p * pageSize), total: all.length, page: p, pageSize };
}

/** What a trace delete request removes: { keepItems, removed } or { error }. */
export function removeTraces(items, body) {
  const b = body || {};
  if (b.all === true) return { keepItems: [], removed: items.length };
  if (Array.isArray(b.ids) && b.ids.length) {
    const ids = new Set(b.ids.map((x) => Number(x)));
    const keepItems = items.filter((t) => !ids.has(Number(t.id)));
    return { keepItems, removed: items.length - keepItems.length };
  }
  if (b.filters && typeof b.filters === "object") {
    const f = traceFiltersFrom(b.filters);
    if (!Object.keys(f).length) return { error: "filters named nothing to match; send all: true to delete everything" };
    const gone = new Set(matchingTraces(items, f).map((t) => t.id));
    const keepItems = items.filter((t) => !gone.has(t.id));
    return { keepItems, removed: items.length - keepItems.length };
  }
  return { error: "name the traces to delete: ids, filters, or all: true" };
}

/** The NDJSON export in the spec/06 trace format: one transaction per line, { trace, origin, site, events }. */
/** One kept trace as a spec/06 export line (Format); haxcms, caller and actor only when they were recorded. */
export function traceLine(t) {
  return { format: TRACE_FORMAT, trace: t.trace ?? null, origin: t.origin ?? null, site: t.site ?? null, ...(t.haxcms ? { haxcms: t.haxcms } : {}), ...(t.caller ? { caller: t.caller } : {}), ...(t.actor ? { actor: t.actor } : {}), events: Array.isArray(t.events) ? t.events : [] };
}

export function renderTraces(items) {
  // one transaction per line (spec/06, Format)
  return items.map((t) => JSON.stringify(traceLine(t)) + "\n").join("");
}

// a kept trace by its record id (the table's rowKey), from a query value; null when it is not kept
function keptTrace(items, value) {
  const id = Number(value);
  return Number.isInteger(id) && id > 0 ? items.find((t) => t.id === id) || null : null;
}

// how a kept trace is named in the Replay and Compare with pickers
function traceOption(t) {
  return [`#${t.id}`, t.op || t.origin || "", t.status ?? ""].filter((x) => x !== "").join(" · ");
}

function tracesScreen(items, query, tracesOn) {
  const view = tracePage(items, query);
  const ops = [...new Set(items.map((t) => t.op).filter((x) => typeof x === "string" && x !== ""))].sort();
  // Replay (spec/07 7.1a, trace block): the row's Replay button sets replay; Compare with picks a second trace
  const replay = keptTrace(items, query.replay);
  const compare = replay ? keptTrace(items, query.compare) : null;
  const both = compare && compare.id !== replay.id ? compare : null;
  const asked = query.replay !== undefined && query.replay !== "";
  const values = { view: "traces", op: view.filters.op || "", flag: view.filters.flag || "", replay: replay ? String(replay.id) : "", ...(replay ? { compare: both ? String(both.id) : "" } : {}) };
  const pick = (none, skip) => Object.fromEntries([["", none], ...[...items].reverse().filter((t) => !skip || t.id !== skip.id).map((t) => [String(t.id), traceOption(t)])]);
  const happened = (t) => TRACE_FLAGS.filter((k) => t[k] === true).join(", ");
  return {
    title: "Log",
    description: "One trace per transaction, newest first: every hook, the storage scope, the site lock and each file read or written.",
    query: { ...values, page: view.page, pageSize: view.pageSize },
    blocks: [
      ...(tracesOn ? [] : [{ type: "notice", level: "info", text: "Trace recording is off. These are the traces kept from when it was on; turn on Record traces in the settings to record more." }]),
      ...(asked && !replay ? [{ type: "notice", level: "warning", text: "That trace is no longer kept." }] : []),
      { type: "stats", items: [{ label: "Traces", value: items.length }, { label: "Vetoed", value: items.filter((t) => t.veto === true).length, level: "warning" }, { label: "Refused writes", value: items.filter((t) => t.refused === true).length, level: "error" }] },
      {
        type: "filters",
        fields: [
          VIEW_FIELD,
          { property: "op", title: "Operation", inputMethod: "select", options: Object.fromEntries([["", "Any"], ...ops.map((o) => [o, o])]) },
          { property: "flag", title: "Happened", inputMethod: "select", options: { "": "Anything", veto: "A veto", refused: "A refused write" } },
          { property: "replay", title: "Replay", inputMethod: "select", options: pick("None") },
          ...(replay ? [{ property: "compare", title: "Compare with", inputMethod: "select", options: pick("Nothing", replay) }] : []),
        ],
        values,
      },
      {
        type: "actions",
        items: [
          { id: "export-traces", label: "Export", icon: "icons:file-download", operation: "logTraceExport", filters: true, download: { param: "format", formats: [{ value: "ndjson", label: "NDJSON" }] } },
          { id: "delete-selected-traces", label: "Delete selected", icon: "icons:delete", variant: "danger", operation: "logTraceDelete", selection: "required", confirm: "Delete the selected traces? This cannot be undone." },
          { id: "delete-matching-traces", label: "Delete matching", icon: "icons:delete-sweep", variant: "danger", operation: "logTraceDelete", filters: true, confirm: "Delete every trace matching the filters? This cannot be undone." },
          { id: "delete-all-traces", label: "Delete all", icon: "icons:delete-forever", variant: "danger", operation: "logTraceDelete", body: { all: true }, confirm: "Delete every trace? This cannot be undone." },
        ],
      },
      ...(replay ? [{ type: "trace", caption: `Trace ${traceOption(replay)}${both ? `, compared with ${traceOption(both)}` : ""}`, trace: traceLine(replay), ...(both ? { compare: traceLine(both) } : {}) }] : []),
      {
        type: "table",
        caption: "Traces",
        columns: [
          { key: "time", label: "Time", kind: "time" },
          { key: "origin", label: "Origin", kind: "code" },
          { key: "op", label: "Operation", kind: "code" },
          { key: "generatedBy", label: "Generated by" },
          { key: "status", label: "Status", kind: "number" },
          { key: "events", label: "Events", kind: "number" },
          { key: "durationMs", label: "Duration (ms)", kind: "number" },
          { key: "happened", label: "Happened" },
        ],
        rows: view.items.map((t) => ({ id: t.id, time: t.time ?? null, origin: t.origin ?? null, op: t.op ?? null, generatedBy: generatedBy(t), status: t.status ?? null, events: Array.isArray(t.events) ? t.events.length : 0, durationMs: t.durationMs ?? 0, happened: happened(t) })),
        rowKey: "id",
        select: true,
        rowAction: { label: "Replay", icon: "av:play-arrow", param: "replay" },
        empty: Object.keys(view.filters).length ? "No traces match these filters." : tracesOn ? "No traces yet: each request that runs a transaction adds one." : "No traces are kept.",
        paging: { page: view.page, pageSize: view.pageSize, total: view.total, pageSizes: PAGE_SIZES },
      },
    ],
  };
}
