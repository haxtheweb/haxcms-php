// Says what the site sells: a Service with its own Offer next to core's free-to-read one. On the page "bad" it
// returns a graph core must refuse; the Service description tries to close the script tag (mirrors src/php/Plugin.php)
export default {
  hooks: {
    /** Implements hook describe.before. */
    "describe.before": async (ctx) => {
      if (ctx.subject.page && ctx.subject.page.id === "bad") return { ...ctx.subject, graph: "not a graph" };
      const service = { "@type": "Service", name: "Site setup", description: "</script><b>x</b>", offers: { "@type": "Offer", price: "75", priceCurrency: "USD" } };
      return { ...ctx.subject, graph: [...ctx.subject.graph, service] };
    },
    /** Implements hook describe.after. */
    "describe.after": async (ctx) => {
      ctx.log.info(`fx-describe saw ${ctx.subject.graph.map((n) => n["@type"]).join(",")}`);
    },
  },
};
