// Log (Node). Mirrored in src/php/Plugin.php; the logic is in log.js.
import { append, kept, normalize, keep, page, filtersFrom, matching, remove, render, day, screen, traceRecord, appendTrace, keepTraces, tracePage, traceFiltersFrom, matchingTraces, removeTraces, renderTraces } from "./log.js";

export default {
  contracts: {
    "log.sink": {
      /**
       * Implements contract log.sink, operation write.
       *
       * Adds each entry core hands over (its own server-side failures and every plugin's ctx.log) to the stored history, capped at maxEntries; entries below the level setting are dropped.
       *
       * @param {object} ctx    Platform context (spec/13); ctx.settings.level and ctx.settings.maxEntries.
       * @param {object} entry  { time, level, plugin, scope, message }.
       * @returns {Promise<void>}
       */
      async write(ctx, entry) {
        if (!kept(ctx.settings, entry.level)) return;
        await ctx.storage.update("entries", (stored) => append(stored, entry, ctx.settings));
      },
    },
  },
  hooks: {
    /**
     * Implements hook transaction.after.end.
     *
     * With the traces setting on, keeps the trace core hands over (spec/06, Traces) as one record per transaction, capped at maxTraces. Subscribed with trace: true and traceSetting: traces, so with the setting off core records nothing and this returns at once.
     *
     * @param {object} ctx  Platform context (spec/13); ctx.subject is the transaction, ctx.subject.trace its events.
     * @returns {Promise<null>}
     */
    async "transaction.after.end"(ctx) {
      const events = ctx.subject && ctx.subject.trace;
      if (ctx.settings.traces !== true || !Array.isArray(events)) return null;
      const site = ctx.site && ctx.site.id ? String(ctx.site.id) : null;
      const record = traceRecord(ctx.subject, events, site, new Date(ctx.now()).toISOString());
      await ctx.storage.update("traces", (stored) => appendTrace(stored, record, ctx.settings));
      return null;
    },
  },
  operations: {
    /**
     * Implements operation logList.
     *
     * Returns one page of entries, newest first, filtered by source, lowest level and message text.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @param {object} req  req.query: { plugin, level, q, page, pageSize (default 50, at most 200) }.
     * @returns {Promise<object>}  { items, total, page, pageSize }.
     */
    async logList(ctx, req) {
      const view = page(normalize(await ctx.storage.read("entries")).items, req.query || {});
      return { items: view.items, total: view.total, page: view.page, pageSize: view.pageSize };
    },
    /**
     * Implements operation logDelete.
     *
     * Deletes the entries named by id, the entries matching filters, or all of them, and says how many went.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @param {object} req  req.body: { ids } | { filters } | { all: true }.
     * @returns {Promise<object>}  { removed, remaining, message }, or 400 when nothing was named.
     */
    async logDelete(ctx, req) {
      let result = null;
      await ctx.storage.update("entries", (stored) => {
        const log = normalize(stored);
        result = remove(log.items, req.body);
        return result.error ? stored : { next: log.next, items: result.keepItems };
      });
      if (result.error) return { status: 400, body: { error: result.error } };
      return { removed: result.removed, remaining: result.keepItems.length, message: `Deleted ${result.removed} ${result.removed === 1 ? "entry" : "entries"}.` };
    },
    /**
     * Implements operation logExport.
     *
     * Answers the entries matching the filters, newest first, as a JSON, CSV, NDJSON or text file named for today.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @param {object} req  req.query: { format (default csv), plugin, level, q }.
     * @returns {Promise<object>}  { status, headers, body }.
     */
    async logExport(ctx, req) {
      const q = req.query || {};
      const format = q.format || "csv";
      const file = render(matching(normalize(await ctx.storage.read("entries")).items, filtersFrom(q)), format);
      if (!file) return { status: 400, body: { error: `unknown format "${format}"; use json, csv, ndjson or txt` } };
      return { status: 200, headers: { "content-type": file.type, "content-disposition": `attachment; filename="haxcms-log-${day(ctx.now())}.${file.ext}"` }, body: file.body };
    },
    /**
     * Implements operation logScreen.
     *
     * Builds the log's screen in the workbench for one query: counts, filters, export and delete actions, and a page of entries.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @param {object} req  req.query: { plugin, level, q, page, pageSize }.
     * @returns {Promise<object>}  A screen document (schema/admin-screen.schema.json).
     */
    async logScreen(ctx, req) {
      return screen(await ctx.storage.read("entries"), req.query || {}, await ctx.storage.read("traces"), ctx.settings.traces === true);
    },
    /**
     * Implements operation logTraceList.
     *
     * Returns one page of kept traces, newest first, filtered by operation and by whether a veto or a refused write happened.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @param {object} req  req.query: { op, flag (veto | refused), page, pageSize (default 50, at most 200) }.
     * @returns {Promise<object>}  { items, total, page, pageSize }.
     */
    async logTraceList(ctx, req) {
      const view = tracePage(normalize(await ctx.storage.read("traces")).items, req.query || {});
      return { items: view.items, total: view.total, page: view.page, pageSize: view.pageSize };
    },
    /**
     * Implements operation logTraceDelete.
     *
     * Deletes the traces named by id, the traces matching filters, or all of them, and says how many went.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @param {object} req  req.body: { ids } | { filters } | { all: true }.
     * @returns {Promise<object>}  { removed, remaining, message }, or 400 when nothing was named.
     */
    async logTraceDelete(ctx, req) {
      let result = null;
      await ctx.storage.update("traces", (stored) => {
        const t = normalize(stored);
        result = removeTraces(t.items, req.body);
        return result.error ? stored : { next: t.next, items: result.keepItems };
      });
      if (result.error) return { status: 400, body: { error: result.error } };
      return { removed: result.removed, remaining: result.keepItems.length, message: `Deleted ${result.removed} ${result.removed === 1 ? "trace" : "traces"}.` };
    },
    /**
     * Implements operation logTraceExport.
     *
     * Answers the traces matching the filters, newest first, as newline-delimited JSON in the spec/06 trace format, one transaction per line, in a file named for today.
     *
     * @param {object} ctx  Platform context (spec/13).
     * @param {object} req  req.query: { format (ndjson, the default and only one), op, flag }.
     * @returns {Promise<object>}  { status, headers, body }.
     */
    async logTraceExport(ctx, req) {
      const q = req.query || {};
      const format = q.format || "ndjson";
      if (format !== "ndjson") return { status: 400, body: { error: `unknown format "${format}"; traces export as ndjson` } };
      const body = renderTraces(matchingTraces(normalize(await ctx.storage.read("traces")).items, traceFiltersFrom(q)));
      return { status: 200, headers: { "content-type": "application/x-ndjson", "content-disposition": `attachment; filename="haxcms-traces-${day(ctx.now())}.ndjson"` }, body };
    },
  },
  /**
   * Implements schedule rotate.
   *
   * Keeps only the newest maxEntries entries and maxTraces traces; writes already cap the size, and this trims a backlog after a setting is lowered.
   *
   * @param {object} ctx  Platform context (spec/13).
   * @returns {Promise<void>}
   */
  async rotate(ctx) {
    await ctx.storage.update("entries", (stored) => {
      const log = normalize(stored);
      return { next: log.next, items: log.items.slice(-keep(ctx.settings)) };
    });
    // traces kept from when trace mode was on, after maxTraces is lowered; nothing to do when none were ever kept
    if ((await ctx.storage.read("traces")) == null) return;
    await ctx.storage.update("traces", (stored) => {
      const t = normalize(stored);
      return { next: t.next, items: t.items.slice(-keepTraces(ctx.settings)) };
    });
  },
};
