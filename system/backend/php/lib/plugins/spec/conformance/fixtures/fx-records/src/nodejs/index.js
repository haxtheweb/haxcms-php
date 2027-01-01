// Defines an entity other plugins may ship records of (spec/04, Shipped records), the way views defines a view
const answer = (r) => (r.veto ? { status: r.veto.status, body: { error: r.veto.message } } : { status: 200, body: r });
export default { operations: {
  async fxRecordsList(ctx) { return { cards: await ctx.entities.list("fxCard"), other: await ctx.entities.list("fxPrivateCard") }; },
  async fxRecordsSave(ctx, req) { return answer(await ctx.entities.save("fxCard", req.body)); },
  async fxRecordsDelete(ctx, req) { return answer(await ctx.entities.delete("fxCard", req.body.uuid)); },
  // "Make a copy": the shipped record as it is now, under a new uuid
  async fxRecordsCopy(ctx, req) {
    const from = await ctx.entities.get("fxCard", req.body.uuid);
    if (!from) return { status: 404, body: { error: "no such card" } };
    return answer(await ctx.entities.save("fxCard", { ...from, uuid: req.body.as, title: `${from.title} (copy)` }));
  },
  async fxRecordsViews(ctx) { return { views: await ctx.entities.views(), pageFields: await ctx.entities.viewFields("page") }; },
  async fxRecordsWho(ctx, req) { return { by: await ctx.entities.shippedBy("fxCard", req.body.uuid) }; },
} };
