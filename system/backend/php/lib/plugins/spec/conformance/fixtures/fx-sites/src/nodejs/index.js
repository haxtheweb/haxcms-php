// ctx.sites probe: what a system plugin with sites:read is told about the sites of this HAXcms
export default { operations: {
  async fxSitesList(ctx) { return { sites: await ctx.sites.list() }; },
  async fxSitesOne(ctx, req) { return { site: await ctx.sites.get(req.query.name), content: await ctx.sites.content(req.query.name, req.query.page) }; },
} };
