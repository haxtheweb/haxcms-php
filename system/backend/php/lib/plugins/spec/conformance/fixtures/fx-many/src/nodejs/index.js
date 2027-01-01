// Saves many records in one call (spec/13, entities.saveMany). Every hook notes the record and how many the store held
// when it ran, so the notes show when the list was written and how often.
const note = async (ctx, hook) => {
  const held = Object.keys((await ctx.storage.read("lines"))?.fxLine || {}).length;
  await ctx.storage.update("seen", (seen) => [...(seen || []), `${hook} ${ctx.subject.title}, ${held} stored`]);
};
const before = async (ctx) => {
  await note(ctx, "before");
  if (ctx.subject.title === "No") return ctx.veto("not this one", 422);
  return { ...ctx.subject, title: ctx.subject.title.trim() };
};
const after = (ctx) => note(ctx, "after");
const said = (r) => ({ title: r.record ? r.record.title : null, veto: r.veto ? r.veto.message : null });
export default {
  hooks: { "entity.before.create": before, "entity.before.update": before, "entity.after.create": after, "entity.after.update": after },
  operations: {
    async fxManySave(ctx, req) { return { saved: (await ctx.entities.saveMany("fxLine", req.body.records)).map(said) }; },
    async fxManyOneByOne(ctx, req) {
      const saved = [];
      for (const r of req.body.records) saved.push(said(await ctx.entities.save("fxLine", r)));
      return { saved };
    },
    async fxManySeen(ctx) {
      const seen = (await ctx.storage.read("seen")) || [];
      await ctx.storage.write("seen", []);
      return { seen, titles: (await ctx.entities.list("fxLine")).map((r) => r.title).sort() };
    },
  },
};
