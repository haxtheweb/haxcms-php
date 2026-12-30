// PageSpeed (Node). Mirrored in src/php/Plugin.php. Fills the result audit.pagespeed of the core contract insights.check.
const NAME = "audit.pagespeed";
// only what is shown: the whole answer is several hundred kilobytes
const FIELDS = "analysisUTCTimestamp%2ClighthouseResult%28fetchTime%2CruntimeError%2Ccategories%29";
const CATEGORIES = [["performance", "Performance"], ["accessibility", "Accessibility"], ["best-practices", "Best practices"], ["seo", "SEO"]];
const API = `https://www.googleapis.com/pagespeedonline/v5/runPagespeed?strategy=MOBILE&category=PERFORMANCE&category=ACCESSIBILITY&category=BEST_PRACTICES&category=SEO&fields=${FIELDS}`;
// percent-encoded as PHP's rawurlencode does it, so both runtimes ask for the same address
const encode = (v) => encodeURIComponent(v).replace(/[!'()*]/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`);
const ADDRESS = /^https?:\/\/[a-z0-9-]+(?:\.[a-z0-9-]+)+(?::\d+)?(?:[/?#]\S*)?$/i;

const none = (reason) => ({ status: "unavailable", reason, checkedAt: null, findings: [] });
// Lighthouse's own bands
const tone = (value) => (value >= 90 ? "good" : value >= 50 ? "fair" : "poor");
// 400 also means a key Google does not know: it names the key in its message
function reasonFor(status, body) {
  if (status === 429) return "rate-limited";
  const message = String((body && body.error && body.error.message) || "");
  if (status === 401 || status === 403 || (status === 400 && /api key/i.test(message))) return "key";
  return status === 400 || status === 500 ? "unreachable" : "failed";
}

export default {
  contracts: {
    "insights.check": {
      /**
       * Implements contract insights.check, operation check.
       *
       * Answers audit.pagespeed: the last saved scores, or new ones from Google when input.fresh is set. Google runs
       * Lighthouse while the request waits, which can take up to a minute.
       *
       * @param {object} ctx
       * @param {object} input  { url?: the site's public address, fresh?: true }
       * @returns {Promise<object>}  { results: { "audit.pagespeed": { status, reason?, checkedAt, findings, summary? } } }
       */
      async check(ctx, input) {
        const answer = (result) => ({ results: { [NAME]: result } });
        const url = String((input && input.url) || (ctx.site && ctx.site.hasUrl !== false && ctx.site.url) || "");
        if (!ADDRESS.test(url)) return answer(none("no-address"));
        if (!input || input.fresh !== true) {
          const saved = await ctx.storage.read("last");
          return answer(saved && saved.url === url ? { status: saved.status, checkedAt: saved.checkedAt, findings: [], summary: saved.summary } : none("not-checked"));
        }
        let res, body;
        try {
          // the key travels in a header, so it is in no address a proxy or an error could write down
          res = await ctx.fetch(`${API}&url=${encode(url)}`, { headers: { accept: "application/json", "x-goog-api-key": String(ctx.settings.apiKey) }, timeoutMs: 55000 });
          body = await res.json().catch(() => null);
        } catch (e) {
          ctx.log.warn(`PageSpeed: ${e.message}`);
          return answer(none("failed"));
        }
        if (res.status !== 200) {
          ctx.log.warn(`PageSpeed answered ${res.status}`);
          return answer(none(reasonFor(res.status, body)));
        }
        const report = (body && body.lighthouseResult) || {};
        const scores = [];
        for (const [id, title] of CATEGORIES) {
          const score = report.categories && report.categories[id] && report.categories[id].score;
          if (typeof score !== "number") continue;
          const value = Math.round(score * 100);
          scores.push({ id, title, value, max: 100, tone: tone(value) });
        }
        if (!scores.length) return answer(none(report.runtimeError ? "unreachable" : "failed"));
        const at = String(report.fetchTime || body.analysisUTCTimestamp || "");
        const last = {
          url,
          status: scores.length === CATEGORIES.length ? "ok" : "partial",
          checkedAt: /^\d{4}-\d\d-\d\dT/.test(at) ? at : new Date(ctx.now()).toISOString(),
          summary: { url, report: `https://pagespeed.web.dev/analysis?url=${encode(url)}`, device: "phone", scores },
        };
        await ctx.storage.write("last", last);
        return answer({ status: last.status, checkedAt: last.checkedAt, findings: [], summary: last.summary });
      },
    },
  },
};
