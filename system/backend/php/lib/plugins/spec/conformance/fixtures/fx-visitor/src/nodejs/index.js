// Who is visiting (spec/05): each operation answers what it was told
const told = (ctx) => ({ visitor: ctx.visitor, user: ctx.user ? ctx.user.id : null, knows: ctx.site.knowsVisitors });
export default { operations: {
  async fxVisitorMine(ctx) { return told(ctx); },
  async fxVisitorMaybe(ctx) { return { status: 200, headers: { "Cache-Control": "public, max-age=300" }, body: told(ctx) }; },
  async fxVisitorPlain(ctx) { return told(ctx); },
} };
