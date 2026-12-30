// Conformance fixture for the records core saves outside pages, files and site.json (conformance/core-saves.json):
// regions, templates, a theme's settings and the system settings. Logs "<hook> <type> <id> [<setting names>]" for every
// call, with " was" at the end when it was handed the stored record. A before hook vetoes a record that says
// "forbidden"; for one that says "please-..." it returns something else, of which core takes only what spec/06 says.
const names = ["entity.before.create", "entity.before.update", "entity.before.delete", "entity.after.create", "entity.after.update", "entity.after.delete"];
const seen = (ctx, name) => {
  const s = ctx.subject || {};
  const settings = s.values ? ` [${Object.keys(s.values).sort().join(",")}]` : "";
  ctx.log.info(`${name} ${ctx.entityType} ${s.id || "-"}${settings}${ctx.previous ? " was" : ""}`);
  if (!name.includes(".before.")) return;
  const text = JSON.stringify([s.title, s.content, s.values]);
  if (text.includes("forbidden")) return ctx.veto("fx-core-saves: forbidden");
  if (text.includes("please-mark")) {
    if (s.values) return { ...s, values: { tagline: "changed by a plugin", jpegQuality: 1 } };
    return { ...s, id: "changed", title: "changed by a plugin", content: `${s.content}<p>marked</p><script>alert(1)</script>` };
  }
  if (text.includes("please-break")) return { ...s, content: { not: "text" } };
  if (text.includes("please-grow")) return { ...s, content: "x".repeat(1048577) };
};
export default { hooks: Object.fromEntries(names.map((n) => [n, async (ctx) => seen(ctx, n)])) };
