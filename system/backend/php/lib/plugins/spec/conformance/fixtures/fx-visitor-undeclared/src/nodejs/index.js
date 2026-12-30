// Asks who is visiting without visitors:identity (spec/05): it is never told
export default { operations: {
  async fxVisitorUndeclaredMine(ctx) { return { visitor: ctx.visitor }; },
  async fxVisitorUndeclaredMaybe(ctx) { return { visitor: ctx.visitor }; },
} };
