// Publish scheduler (Node). Mirrored in src/php/Plugin.php.
const NS = "publish-scheduler";
// how long a page cache may keep a page (spec/06): a page rendered this close to a change is not kept
const CACHED_MS = 10 * 60 * 1000;
const mine = (p) => (p.metadata && p.metadata.plugins && p.metadata.plugins[NS]) || {};
// ---- times: typed and shown in the site's time zone ("2027-01-15 09:00"), kept as ISO date-times ----
const wall = (ms, zone) => {
  const p = Object.fromEntries(new Intl.DateTimeFormat("en-CA", { timeZone: zone, hourCycle: "h23", year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit" }).formatToParts(new Date(ms)).map((x) => [x.type, x.value]));
  return `${p.year}-${p.month}-${p.day} ${p.hour}:${p.minute}`;
};
const known = (zone) => { try { wall(0, zone); return true; } catch { return false; } };
const zoneOf = (ctx) => (known(ctx.settings.timeZone || "UTC") ? ctx.settings.timeZone || "UTC" : "UTC");
/** "2027-01-15 09:00" in a zone as an ISO date-time; null for nothing typed, undefined for something that is not a time. */
function typed(text, zone) {
  const s = String(text ?? "").trim();
  if (s === "") return null;
  const m = /^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})$/.exec(s);
  const asUtc = m ? Date.parse(`${m[1]}T${m[2]}:00Z`) : NaN;
  if (Number.isNaN(asUtc) || !new Date(asUtc).toISOString().startsWith(m[1])) return undefined;
  // the zone's offset at that moment: twice, because the first guess may fall on the other side of a clock change
  let at = asUtc;
  for (let i = 0; i < 2; i++) at = asUtc - (Date.parse(`${wall(at, zone).replace(" ", "T")}:00Z`) - at);
  return new Date(at).toISOString();
}

/** Keep the moment the next page is due, or null. */
async function plan(ctx) {
  const times = (await ctx.entities.list("page")).flatMap((p) => [mine(p).publishAt, mine(p).unpublishAt]).filter(Boolean).map((t) => Date.parse(t)).filter((t) => !Number.isNaN(t));
  await ctx.storage.write("next", { at: times.length ? Math.min(...times) : null });
}

const valid = (v) => v === null || v === undefined || !Number.isNaN(Date.parse(v));

const plugin = {
  hooks: {
    /**
     * Implements hook config.before.save.
     *
     * Refuses a time zone that is not a known one.
     *
     * @param {object} ctx  ctx.subject: the settings being saved (values).
     * @returns {Promise<object>}  the settings, or a veto.
     */
    "config.before.save": async (ctx) => {
      const z = ctx.subject.values.timeZone;
      if (z && !known(z)) return ctx.veto(`"${z}" is not a time zone; use one like America/New_York`, 422);
      return ctx.subject;
    },
    /**
     * Implements hook render.before.
     *
     * When someone opens a page after a time has passed, publishes and unpublishes what is due before the page is
     * answered. In the last ten minutes before the next time, pages are kept out of the page cache, so no visitor gets
     * one that was kept from before the change.
     *
     * @param {object} ctx  ctx.subject: the render context (mode, cacheable).
     * @returns {Promise<object|undefined>}  the context, not cacheable when a change is near.
     */
    "render.before": async (ctx) => {
      if (ctx.subject.mode !== "dynamic") return;
      const next = (await ctx.storage.read("next")) || {};
      if (!next.at) return;
      if (next.at <= ctx.now()) await plugin.publishDue(ctx);
      else if (next.at - ctx.now() > CACHED_MS) return;
      ctx.subject.cacheable = false;
      return ctx.subject;
    },
    /**
     * Implements hook plugin.after.enable.
     *
     * Finds times already on the pages, so a site made from a copy keeps its schedule.
     *
     * @param {object} ctx  ctx.subject: the plugin that was turned on.
     * @returns {Promise<undefined>}
     */
    "plugin.after.enable": async (ctx) => { if (ctx.subject && ctx.subject.id === NS && ctx.site) await plan(ctx); },
  },
  operations: {
    /**
     * Implements operation publishSchedulerScreen.
     *
     * The screen Configure opens: fields to set a page's times, and the pages that have one.
     *
     * @param {object} ctx
     * @param {object} req  req.query: the values typed so far (page, publishAt, unpublishAt).
     * @returns {Promise<object>}  a screen document (schema/admin-screen.schema.json).
     */
    async publishSchedulerScreen(ctx, req) {
      const q = req.query || {};
      const zone = zoneOf(ctx);
      const pages = await ctx.entities.list("page");
      const show = (t) => (t ? wall(Date.parse(t), zone) : "");
      const values = { page: String(q.page || ""), publishAt: String(q.publishAt || ""), unpublishAt: String(q.unpublishAt || "") };
      return {
        title: "Publish scheduler",
        description: `Times are in ${zone}. A page changes when someone opens the site after its time, or within 15 minutes when nobody does.`,
        query: values,
        blocks: [
          { type: "filters", fields: [
            { property: "page", title: "Page", inputMethod: "select", options: Object.fromEntries([["", "Choose a page"], ...pages.map((p) => [p.id, p.title || p.id])]) },
            { property: "publishAt", title: "Publish at", description: "Such as 2027-01-15 09:00; empty for none", inputMethod: "textfield" },
            { property: "unpublishAt", title: "Unpublish at", description: "Such as 2027-02-01 17:00; empty for none", inputMethod: "textfield" },
          ], values },
          { type: "actions", items: [{ id: "plan", label: "Set times", icon: "icons:schedule", variant: "primary", operation: "publishSchedulerPlan", filters: true }] },
          {
            type: "table",
            caption: "Scheduled pages",
            columns: [{ key: "page", label: "Page" }, { key: "now", label: "Now" }, { key: "publish", label: "Publish at" }, { key: "unpublish", label: "Unpublish at" }],
            rows: pages.filter((p) => mine(p).publishAt || mine(p).unpublishAt).map((p) => ({ id: p.id, page: p.title || p.id, now: (p.metadata || {}).published === false ? "Unpublished" : "Published", publish: show(mine(p).publishAt), unpublish: show(mine(p).unpublishAt) })),
            rowKey: "id",
            select: true,
            empty: "No page has a time set.",
          },
          { type: "actions", items: [{ id: "clear", label: "Clear times", icon: "icons:clear", operation: "publishSchedulerClear", selection: "required" }] },
        ],
      };
    },
    /**
     * Implements operation publishSchedulerPlan.
     *
     * Sets a page's times from the screen's fields.
     *
     * @param {object} ctx
     * @param {object} req  req.body.filters { page, publishAt, unpublishAt }, times as typed.
     * @returns {Promise<object>}  { message }, or a 404/409/422 response.
     */
    async publishSchedulerPlan(ctx, req) {
      const f = (req.body && req.body.filters) || {};
      const zone = zoneOf(ctx);
      const publishAt = typed(f.publishAt, zone);
      const unpublishAt = typed(f.unpublishAt, zone);
      if (!f.page) return { status: 422, body: { error: "Choose a page first" } };
      if (publishAt === undefined || unpublishAt === undefined) return { status: 422, body: { error: "Write times like 2027-01-15 09:00" } };
      const r = await plugin.operations.publishSchedulerSet(ctx, { params: { pageId: String(f.page) }, body: { publishAt, unpublishAt } });
      return r.status ? r : { message: publishAt || unpublishAt ? "Times set" : "Times cleared" };
    },
    /**
     * Implements operation publishSchedulerClear.
     *
     * Clears the times of the pages checked on the screen.
     *
     * @param {object} ctx
     * @param {object} req  req.body.ids: page ids.
     * @returns {Promise<object>}  { message }.
     */
    async publishSchedulerClear(ctx, req) {
      let n = 0;
      for (const id of (req.body && Array.isArray(req.body.ids) ? req.body.ids : []).map(String)) {
        const r = await plugin.operations.publishSchedulerSet(ctx, { params: { pageId: id }, body: { publishAt: null, unpublishAt: null } });
        if (!r.status) n++;
      }
      return { message: `Cleared ${n} ${n === 1 ? "page" : "pages"}` };
    },
    /**
     * Implements operation publishSchedulerSet.
     *
     * Sets or clears a page's publishAt and unpublishAt times, stored in metadata.plugins.publish-scheduler.
     *
     * @param {object} ctx
     * @param {object} req  req.params.pageId and req.body { publishAt, unpublishAt }.
     * @returns {object}  { pageId, publishAt, unpublishAt }, or a 404/409/422 response.
     */
    async publishSchedulerSet(ctx, req) {
      const page = await ctx.entities.get("page", req.params.pageId);
      if (!page) return { status: 404, body: { error: "no such page" } };
      const b = req.body || {};
      if (!valid(b.publishAt) || !valid(b.unpublishAt)) return { status: 422, body: { error: "publishAt and unpublishAt are ISO date-times" } };
      const next = { ...mine(page) };
      for (const k of ["publishAt", "unpublishAt"]) if (k in b) { if (b[k]) next[k] = new Date(b[k]).toISOString(); else delete next[k]; }
      page.metadata = { ...(page.metadata || {}), plugins: { ...((page.metadata || {}).plugins || {}), [NS]: next } };
      const r = await ctx.entities.save("page", page);
      if (r.veto) return { status: 409, body: { error: r.veto.message } };
      await plan(ctx);
      return { pageId: page.id, ...next };
    },
    /**
     * Implements operation publishSchedulerDue.
     *
     * Lists the pages that have a publish or unpublish time set.
     *
     * @param {object} ctx
     * @returns {array}  { pageId, title, publishAt, unpublishAt } per page.
     */
    async publishSchedulerDue(ctx) {
      return (await ctx.entities.list("page")).filter((p) => mine(p).publishAt || mine(p).unpublishAt).map((p) => ({ pageId: p.id, title: p.title, ...mine(p) }));
    },
  },
  /**
   * Implements schedule publish.
   *
   * Publishes and unpublishes the pages whose times have passed. Core calls it every 15 minutes, and render.before when
   * someone opens a page after a time has passed.
   *
   * @param {object} ctx
   * @returns {object}  { published, unpublished } counts.
   */
  async publishDue(ctx) {
    const now = ctx.now();
    let published = 0, unpublished = 0;
    for (const page of await ctx.entities.list("page")) {
      const s = { ...mine(page) };
      let change = null;
      if (s.publishAt && Date.parse(s.publishAt) <= now) { change = true; delete s.publishAt; published++; }
      if (s.unpublishAt && Date.parse(s.unpublishAt) <= now) { change = false; delete s.unpublishAt; unpublished++; }
      if (change === null) continue;
      page.metadata = { ...(page.metadata || {}), published: change, plugins: { ...((page.metadata || {}).plugins || {}), [NS]: s } };
      await ctx.entities.save("page", page);
    }
    await plan(ctx);
    if (published || unpublished) ctx.log.info(`published ${published}, unpublished ${unpublished}`);
    return { published, unpublished };
  },
};

export default plugin;
