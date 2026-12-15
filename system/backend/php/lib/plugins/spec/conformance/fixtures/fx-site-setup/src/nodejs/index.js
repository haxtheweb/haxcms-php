// Logs where it was turned on; on a site it places one region record and takes it away again on disable
// (mirrors src/php/Plugin.php). The unscoped and the site-scoped plugin.after.enable subscriptions share one handler,
// so it runs once in a system engine and twice in a site engine.
export default {
  hooks: {
    "plugin.after.enable": async (ctx) => {
      const s = ctx.subject;
      ctx.log.info(`fx-site-setup enabled scope=${s.scope} site=${s.siteId || "-"}`);
      if (s.scope !== "site" || !s.options || s.options.place === false) return;
      if (await ctx.entities.get("region", "fx-site-setup")) return;
      await ctx.entities.save("region", { id: "fx-site-setup", title: "Fixture region", metadata: { region: s.options.region, visibility: "everywhere", page: null }, content: "<p>fixture</p>" });
    },
    "plugin.after.disable": async (ctx) => {
      ctx.log.info(`fx-site-setup disabled scope=${ctx.subject.scope}`);
      await ctx.entities.delete("region", "fx-site-setup");
    },
  },
};
