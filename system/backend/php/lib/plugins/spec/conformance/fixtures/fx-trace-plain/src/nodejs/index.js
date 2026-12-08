// Subscribes to transaction.after.end without asking for a trace: it must never be handed one (spec/06, Traces)
export default {
  operations: {
    async fxTracePlainLast(ctx) { return (await ctx.storage.read("traces")) || { handed: 0, hasTrace: false }; },
  },
  hooks: {
    async "transaction.after.end"(ctx) {
      const before = (await ctx.storage.read("traces")) || { handed: 0 };
      await ctx.storage.write("traces", { handed: (before.handed || 0) + 1, hasTrace: !!(ctx.subject && "trace" in ctx.subject) });
      return null;
    },
  },
};
