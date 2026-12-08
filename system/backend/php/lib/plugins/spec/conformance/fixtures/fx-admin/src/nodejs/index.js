// Admin panel probe: a settings form and a screen (spec/07, Plugin screens)
export default { operations: {
  async fxAdminScreen(ctx) { return { title: "Admin probe", query: { page: 1 }, blocks: [{ type: "notice", level: "info", text: ctx.settings.greeting || "hello" }] }; },
} };
