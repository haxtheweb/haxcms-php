// Compare sites (Node). Mirrored in src/php/Plugin.php; the logic is in compare.js.
import { MAX_SITES, chosen, comparable, facts, keyOf, labelOf, paging, pairPages, rowsOf, suggestion, unrelated } from "./compare.js";

const TITLE = "Compare sites";
const DESCRIPTION = "How similar sites differ, and which one is likely the canonical one. Nothing here changes a site.";
const notice = (level, text) => ({ type: "notice", level, text });

export default {
  operations: {
    /**
     * Implements operation compareSitesScreen.
     *
     * Builds the comparison's screen for one query: the site picker, what sets each chosen site apart with the likely canonical one, and two of them page by page, one page side by side when a row is opened.
     *
     * @param {object} ctx  Platform context (spec/13); ctx.sites lists only what the person asking can open.
     * @param {object} req  req.query: { sites, a, b, show, open, page, pageSize }.
     * @returns {Promise<object>}  A screen document (schema/admin-screen.schema.json).
     */
    async compareSitesScreen(ctx, req) {
      const q = req.query || {};
      const all = await ctx.sites.list();
      if (all.length < 2) return { title: TITLE, description: DESCRIPTION, query: {}, blocks: [notice("info", "Comparing needs at least two sites that you can open here.")] };

      const names = chosen(q.sites, all.map((s) => s.name));
      const field = {
        property: "sites", title: "Sites to compare", description: `Choose two or more, up to ${MAX_SITES}.`, inputMethod: "select", multiple: true,
        options: Object.fromEntries(all.map((s) => [s.name, labelOf(s)])),
      };
      const sites = [];
      for (const n of names) { const s = await ctx.sites.get(n); if (s) sites.push(s); }
      if (sites.length < 2) {
        const picked = sites.map((s) => s.name).join(",");
        return { title: TITLE, description: DESCRIPTION, query: { sites: picked }, blocks: [{ type: "filters", fields: [field], values: { sites: picked } }, notice("info", "Choose two or more sites to compare.")] };
      }

      const siteA = sites.find((s) => s.name === q.a) || sites.find((s) => s.name !== q.b);
      const siteB = sites.find((s) => s.name === q.b && s !== siteA) || sites.find((s) => s !== siteA);
      const show = q.show === "all" ? "all" : "differences";
      const labelA = labelOf(siteA);
      const labelB = labelOf(siteB);
      const picked = Object.fromEntries(sites.map((s) => [s.name, labelOf(s)]));
      const values = { sites: sites.map((s) => s.name).join(","), a: siteA.name, b: siteB.name, show };

      const pairs = pairPages(siteA.pages, siteB.pages);
      const changed = new Set();
      for (const pair of pairs) {
        if (!pair.a || !pair.b) continue;
        const left = await ctx.sites.content(siteA.name, pair.a.id);
        const right = await ctx.sites.content(siteB.name, pair.b.id);
        if (comparable(left === null ? "" : left, siteA, siteB) !== comparable(right === null ? "" : right, siteA, siteB)) changed.add(pair);
      }
      const rows = rowsOf(pairs, changed, labelA, labelB);
      const of = (kind) => rows.filter((r) => r.kind === kind).length;
      const shown = show === "all" ? rows : rows.filter((r) => r.kind !== "same");
      const view = paging(q, shown.length);
      const list = facts(sites);
      const canonical = suggestion(list);
      const open = pairs.find((pair) => keyOf(pair) === q.open);

      const blocks = [
        {
          type: "filters",
          fields: [
            field,
            { property: "a", title: "First site, page by page", inputMethod: "select", options: picked },
            { property: "b", title: "Second site, page by page", inputMethod: "select", options: picked },
            { property: "show", title: "Pages shown", inputMethod: "select", options: { differences: "Only differences", all: "Every page" } },
          ],
          values,
        },
        notice(canonical.level, canonical.text),
        {
          type: "table",
          caption: "Chosen sites",
          columns: [
            { key: "site", label: "Site" },
            { key: "pages", label: "Pages", kind: "number" },
            { key: "newestEdit", label: "Newest page edit", kind: "time" },
            { key: "editedSince", label: "Pages edited since created", kind: "number" },
            { key: "onlyHere", label: "Pages only here", kind: "number" },
            { key: "created", label: "Created", kind: "time" },
            { key: "updated", label: "Last updated (any change)", kind: "time" },
            { key: "domain", label: "Domain" },
            { key: "remixedFrom", label: "Remixed from" },
          ],
          rows: list.map((f) => ({
            site: labelOf(f.site), pages: f.site.pages.length, newestEdit: f.newestEdit, editedSince: f.editedSince, onlyHere: f.onlyHere,
            created: f.site.created, updated: f.site.updated, domain: f.site.domain || "", remixedFrom: f.site.remixedFrom ? f.site.remixedFrom.title || f.site.remixedFrom.source || "" : "",
          })),
        },
        ...(unrelated(pairs, siteA, siteB) ? [notice("warning", `${labelA} and ${labelB} have few pages in common, so they may not be versions of the same site.`)] : []),
        {
          type: "stats",
          items: [
            { label: `Only in ${labelA}`, value: of("onlyA") },
            { label: `Only in ${labelB}`, value: of("onlyB") },
            { label: "Changed", value: of("changed") },
            { label: "Same", value: of("same") },
          ],
        },
      ];
      if (open) {
        const side = async (site, label, page) => ({
          label,
          ...(page ? { detail: `${page.title}, last edited ${page.updated ? page.updated.slice(0, 10) : "at an unknown date"}` } : { detail: "This site has no such page" }),
          source: page ? (await ctx.sites.content(site.name, page.id)) || "" : null,
        });
        blocks.push({ type: "compare", caption: `${(open.a || open.b).title}: ${labelA} and ${labelB}`, left: await side(siteA, labelA, open.a), right: await side(siteB, labelB, open.b) });
      }
      blocks.push({
        type: "table",
        caption: show === "all" ? "Every page" : "Pages that differ",
        columns: [
          { key: "page", label: "Page" },
          { key: "address", label: "Address", kind: "code" },
          { key: "status", label: "Status" },
          { key: "differences", label: "What differs" },
          { key: "matchedBy", label: "Matched by" },
          { key: "updatedA", label: `Edited in ${labelA}`, kind: "time" },
          { key: "updatedB", label: `Edited in ${labelB}`, kind: "time" },
        ],
        rowKey: "key",
        rowAction: { label: "Side by side", icon: "icons:compare-arrows", param: "open" },
        rows: shown.slice((view.page - 1) * view.pageSize, view.page * view.pageSize).map((r) => ({ key: r.key, ...r.cells })),
        empty: "These two sites hold the same pages with the same content.",
        paging: view,
      });
      return { title: TITLE, description: DESCRIPTION, query: { ...values, ...(open ? { open: q.open } : {}), page: view.page, pageSize: view.pageSize }, blocks };
    },
  },
};
