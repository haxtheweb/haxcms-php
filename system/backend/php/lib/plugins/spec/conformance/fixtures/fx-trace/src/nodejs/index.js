// Trace probe (spec/06, Traces): keeps the last trace it was handed and answers it without timings, with a
// one-line summary per event and the order of what was written
// the flow: what happened outside hooks, as "kind scope" (a lock as "lock acquired site"), with repeats in a row
// folded into one, so an engine that writes two files for one save (a page and site.json) reads the same
const step = (e) => [e.kind, e.lock, e.scope, e.result && e.result !== "ok" ? `(${e.result})` : null].filter((x) => x).join(" ");
const flowOf = (events) => events.filter((e) => e.kind !== "hook").map(step).filter((x, i, a) => i === 0 || x !== a[i - 1]);
const line = (e) => [e.kind, e.hook || e.lock || e.scope, e.lock ? e.scope : null, e.path, e.result && e.result !== "ok" ? `(${e.result})` : null].filter((x) => x).join(" ");
export default {
  operations: {
    async fxTraceNote(ctx) { await ctx.storage.update("notes", (v) => ({ count: ((v && v.count) || 0) + 1 })); return { ok: true }; },
    // where the last trace came from (spec/06, Traces), with the runtime compared rather than named, so every engine
    // answers the same
    async fxTraceInfo(ctx) {
      const t = (await ctx.storage.read("traces")) || {};
      const info = t.info || null;
      if (!info) return { hasInfo: false };
      return { hasInfo: true, format: info.format, version: info.haxcms.version, target: info.haxcms.target, ownRuntime: info.haxcms.runtime === ctx.haxcms.runtime, caller: info.caller || null, actor: info.actor || null, keys: Object.keys(info).sort() };
    },
    async fxTraceLast(ctx) {
      const t = (await ctx.storage.read("traces")) || { handed: 0, hasTrace: false, events: [] };
      const events = t.events.map((e) => { const { ms, waitedMs, ...rest } = e; void ms; void waitedMs; return rest; });
      // whether this plugin's settings record was written before config.after.save fired (null when either is missing)
      const rec = events.findIndex((e) => e.kind === "write" && e.path === "plugins/fx-trace.json");
      const after = events.findIndex((e) => e.kind === "hook" && e.hook === "config.after.save");
      const recordBeforeAfterSave = rec < 0 || after < 0 ? null : rec < after;
      return { handed: t.handed, hasTrace: t.hasTrace, origin: t.origin, events, summary: events.map(line), flow: flowOf(events), hooks: events.filter((e) => e.kind === "hook").map((e) => e.hook), recordBeforeAfterSave };
    },
  },
  hooks: {
    async "transaction.after.end"(ctx) {
      const before = (await ctx.storage.read("traces")) || { handed: 0 };
      const trace = ctx.subject && ctx.subject.trace;
      const info = ctx.subject && ctx.subject.traceInfo ? ctx.subject.traceInfo : null;
      await ctx.storage.write("traces", { handed: (before.handed || 0) + 1, hasTrace: Array.isArray(trace), origin: ctx.subject.origin, events: Array.isArray(trace) ? trace : [], info });
      return null;
    },
  },
};
