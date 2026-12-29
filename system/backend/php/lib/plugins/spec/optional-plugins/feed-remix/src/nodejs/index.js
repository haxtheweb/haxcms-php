// Feed remix (Node). Mirrored in src/php/Plugin.php; both must answer the same.
import { readFeed, textOf } from "./feed.js";

const MAX_FEEDS = 30;
const TIMEOUT = 5000;
const FIELDS = [
  { name: "title", title: "Title", type: "text" },
  { name: "description", title: "Description", type: "text" },
  { name: "url", title: "Link", type: "link" },
  { name: "source", title: "Feed", type: "text" },
  { name: "author", title: "Author", type: "text" },
  { name: "created", title: "Date", type: "date" },
  { name: "tags", title: "Tags", type: "tags" },
];
const isObject = (v) => !!v && typeof v === "object" && !Array.isArray(v);
const lines = (v) => [...new Set(String(v ?? "").split("\n").map((l) => l.trim()).filter((l) => l !== ""))];
const hostOf = (url) => { const m = /^https?:\/\/([^/?#]*)/i.exec(url); return m ? m[1].toLowerCase() : url; };
const minutesOf = (settings) => { const n = Math.floor(Number(settings.minutes)); return n >= 15 && n <= 10080 ? n : 60; };
/** What is kept, for the feeds in the settings now: [{ address, title, items, checkedAt, error }]. */
const keptOf = (ctx, stored) => lines(ctx.settings.feeds).slice(0, MAX_FEEDS).map((address) => ({ title: hostOf(address), items: [], checkedAt: 0, error: "", ...(isObject(stored) && isObject(stored[address]) ? stored[address] : {}), address }));

/** Read one feed. What went wrong is said in words for the person who added it; the address stays in the log. */
async function read(ctx, address) {
  try {
    const res = await ctx.fetch(address, { timeoutMs: TIMEOUT, headers: { accept: "application/rss+xml, application/atom+xml, application/xml;q=0.9, text/xml;q=0.8" } });
    if (res.status !== 200) return { error: `The feed answered with ${res.status}` };
    return readFeed(typeof res.arrayBuffer === "function" ? textOf(new Uint8Array(await res.arrayBuffer())) : await res.text(), hostOf(address));
  } catch (e) {
    ctx.log.warn(`${address}: ${e.message}`);
    return { error: String(e.message).includes("(redirected)") ? "The feed has moved to another site; use its new address" : "The feed could not be reached" };
  }
}
/**
 * Read the feeds that are due, or all of them. Each is marked as checked before it is fetched, so people arriving together
 * don't all fetch it, and a feed that is down is tried once per interval. Its last good posts stay.
 */
async function refresh(ctx, force) {
  const now = ctx.now();
  const every = minutesOf(ctx.settings) * 60000;
  let due = [];
  const isDue = (f) => force || now - f.checkedAt >= every;
  if (!keptOf(ctx, await ctx.storage.read("feeds")).some(isDue)) return 0;
  await ctx.storage.update("feeds", (stored) => {
    const feeds = keptOf(ctx, stored);
    due = feeds.filter(isDue).map((f) => f.address);
    // feeds no longer in the settings go here
    return Object.fromEntries(feeds.map(({ address, ...f }) => [address, due.includes(address) ? { ...f, checkedAt: now } : f]));
  });
  const answers = await Promise.all(due.map(async (address) => [address, await read(ctx, address)]));
  await ctx.storage.update("feeds", (stored) => {
    const next = isObject(stored) ? { ...stored } : {};
    for (const [address, said] of answers) if (next[address]) next[address] = said.error ? { ...next[address], error: said.error } : { ...next[address], title: said.title, items: said.items, error: "" };
    return next;
  });
  return due.length;
}

export default {
  operations: {
    /**
     * Implements operation feedRemixScreen.
     *
     * The screen under the settings: each feed with how many posts it has, when it was last checked and what is wrong with it, and Refresh.
     *
     * @param {object} ctx
     * @returns {Promise<object>}  a screen document (schema/admin-screen.schema.json)
     */
    async feedRemixScreen(ctx) {
      const feeds = keptOf(ctx, await ctx.storage.read("feeds"));
      const rows = feeds.map((f) => ({ address: f.address, title: f.title, posts: String(f.items.length), checked: f.checkedAt ? new Date(f.checkedAt).toISOString() : null, state: f.error || (f.checkedAt ? "Working" : "Not read yet") }));
      return {
        title: "Feed remix",
        query: {},
        blocks: [
          ...(feeds.length ? [] : [{ type: "notice", level: "info", text: "Add the address of a feed above and save. Then add the Feed remix view to a page." }]),
          { type: "stats", items: [{ label: "Feeds", value: feeds.length }, { label: "Posts", value: feeds.reduce((n, f) => n + f.items.length, 0) }] },
          { type: "table", caption: "Feeds", columns: [{ key: "title", label: "Feed" }, { key: "address", label: "Address", kind: "code" }, { key: "posts", label: "Posts" }, { key: "checked", label: "Last checked", kind: "time" }, { key: "state", label: "State" }], rowKey: "address", rows },
          { type: "actions", items: [{ id: "refresh", operation: "feedRemixRefresh", icon: "icons:refresh", label: "Refresh" }] },
        ],
      };
    },
    /**
     * Implements operation feedRemixRefresh.
     *
     * Reads every feed again now, whatever its age, and has views write the files static copies read.
     *
     * @param {object} ctx
     * @returns {Promise<object>}  { message }
     */
    async feedRemixRefresh(ctx) {
      const count = await refresh(ctx, true);
      await ctx.contracts.call("views.snapshots", "write", {}, { plugin: "views" });
      const failed = keptOf(ctx, await ctx.storage.read("feeds")).filter((f) => f.error).length;
      return { message: failed ? `Read ${count - failed} of ${count} feeds; the list says what is wrong with the rest` : `Read ${count} ${count === 1 ? "feed" : "feeds"}` };
    },
  },
  contracts: {
    "views.source": {
      /**
       * Implements contract views.source, operation describe.
       *
       * Offers one source, the posts of every feed together, with the fields a view can show, filter and sort by.
       *
       * @param {object} ctx
       * @returns {Promise<object>}  { title, sources }
       */
      describe: async (ctx) => { void ctx; return { title: "Feed remix", sources: [{ id: "posts", title: "Posts from feeds", fields: FIELDS }] }; },
      /**
       * Implements contract views.source, operation records.
       *
       * Every post of the feeds in the settings, newest first, one that is in two feeds listed once. Feeds that are due are read first, except while files are being written.
       *
       * @param {object} ctx
       * @param {object} input  { live }
       * @returns {Promise<object>}  { records }
       */
      records: async (ctx, input) => {
        if (input && input.live) await refresh(ctx, false);
        const now = new Date(ctx.now()).toISOString();
        const seen = new Set();
        const records = [];
        for (const item of keptOf(ctx, await ctx.storage.read("feeds")).flatMap((f) => f.items)) {
          const key = item.url || item.id;
          if (seen.has(key)) continue;
          seen.add(key);
          // a post dated ahead would sit on top until its day comes
          records.push({ ...item, created: item.created > now ? now : item.created });
        }
        return { records: records.sort((a, b) => (a.created < b.created ? 1 : a.created > b.created ? -1 : 0)) };
      },
    },
  },
  hooks: {
    /**
     * Implements hook config.before.save.
     *
     * Keeps one web address per line, each once, and refuses anything else by naming the line.
     *
     * @param {object} ctx  ctx.subject: { plugin, scope, siteId?, values }
     * @returns {Promise<object|null>}  the settings, tidied, or nothing when they are not these
     */
    "config.before.save": async (ctx) => {
      if (ctx.subject.plugin !== "feed-remix" || ctx.subject.values.feeds === undefined) return undefined;
      const feeds = lines(ctx.subject.values.feeds);
      const wrong = feeds.find((l) => !/^https?:\/\/[^\s/?#@"'<>]+([/?#][^\s"'<>]*)?$/i.test(l) || l.length > 2000);
      if (wrong) return ctx.veto(`"${[...wrong].slice(0, 80).join("")}" is not a web address; write one per line, like https://example.com/feed.xml`, 422);
      if (feeds.length > MAX_FEEDS) return ctx.veto(`A site can bring together at most ${MAX_FEEDS} feeds`, 422);
      return { ...ctx.subject, values: { ...ctx.subject.values, feeds: feeds.join("\n") } };
    },
    /**
     * Implements hook config.after.save.
     *
     * Reads feeds that were just added, so their posts are there before anyone opens a page.
     *
     * @param {object} ctx  ctx.subject: { plugin, scope, siteId?, values }
     * @returns {Promise<void>}
     */
    "config.after.save": async (ctx) => {
      if (ctx.subject.plugin === "feed-remix" && (await refresh(ctx, false))) await ctx.contracts.call("views.snapshots", "write", {}, { plugin: "views" });
    },
  },
};
