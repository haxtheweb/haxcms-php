// ora (Node). Mirrored in src/php/Plugin.php. Fills the result audit.ora of the core contract insights.check.
const NAME = "audit.ora";
const API = "https://ora.ai/api";
// ora scores a site while the request waits; most take a few seconds
const WAIT = { timeoutMs: 55000 };
const ADDRESS = /^https?:\/\/([a-z0-9-]+(?:\.[a-z0-9-]+)+)(?::\d+)?(\/[^\s?#]*)?(?:[?#]\S*)?$/i;

const none = (reason) => ({ status: "unavailable", reason, checkedAt: null, findings: [] });
// ora's own colors: A is green, B and C are amber, the rest red
const tone = (grade) => (/^a/i.test(grade) ? "good" : /^[bc]/i.test(grade) ? "fair" : "poor");
const reasonFor = (status) => (status === 429 ? "rate-limited" : status === 404 ? "not-scanned" : "failed");

async function ask(ctx, host) {
  // a result younger than 6 hours is returned as it is; an older one is scanned again
  const init = { method: "POST", headers: { "content-type": "application/json", accept: "application/json" }, body: JSON.stringify({ url: host }), ...WAIT };
  let res = await ctx.fetch(`${API}/scan?format=audit`, init);
  if (res.status === 429) {
    // out of scans for today: the last score ora has is still worth showing
    res = await ctx.fetch(`${API}/score/${host}?format=audit`, { headers: { accept: "application/json" }, ...WAIT });
    if (res.status === 404) return { status: 429 };
  }
  return { status: res.status, body: res.status < 300 ? await res.json() : null };
}

export default {
  contracts: {
    "insights.check": {
      /**
       * Implements contract insights.check, operation check.
       *
       * Answers audit.ora: the last saved score, or a new one from ora.ai when input.fresh is set. ora scores a whole
       * host, so a site in a folder of a host it shares is never given that host's score.
       *
       * @param {object} ctx
       * @param {object} input  { url?: the site's public address, fresh?: true }
       * @returns {Promise<object>}  { results: { "audit.ora": { status, reason?, checkedAt, findings, summary? } } }
       */
      async check(ctx, input) {
        const answer = (result) => ({ results: { [NAME]: result } });
        const url = String((input && input.url) || (ctx.site && ctx.site.hasUrl !== false && ctx.site.url) || "");
        const parts = ADDRESS.exec(url);
        if (!parts) return answer(none("no-address"));
        if ((parts[2] || "/") !== "/") return answer(none("whole-host"));
        if (!input || input.fresh !== true) {
          const saved = await ctx.storage.read("last");
          return answer(saved && saved.url === url ? { status: saved.status, checkedAt: saved.checkedAt, findings: [], summary: saved.summary } : none("not-checked"));
        }
        const host = parts[1].toLowerCase();
        let got;
        try { got = await ask(ctx, host); } catch (e) {
          ctx.log.warn(`ora.ai: ${e.message}`);
          return answer(none("failed"));
        }
        const score = got.body && got.body.score;
        if (typeof score !== "number") {
          ctx.log.warn(`ora.ai answered ${got.status} for ${host}`);
          return answer(none(reasonFor(got.status)));
        }
        const grade = String(got.body.grade || "").slice(0, 3);
        const at = String(got.body.scannedAt || "");
        const last = {
          url,
          status: got.body.analysisStatus && got.body.analysisStatus !== "complete" ? "partial" : "ok",
          checkedAt: /^\d{4}-\d\d-\d\dT/.test(at) ? at : new Date(ctx.now()).toISOString(),
          summary: { url, report: `https://ora.ai/score/${host}`, scores: [{ id: "agent-readiness", title: "Agent readiness", value: Math.round(score), max: 100, grade, tone: tone(grade) }] },
        };
        await ctx.storage.write("last", last);
        return answer({ status: last.status, checkedAt: last.checkedAt, findings: [], summary: last.summary });
      },
    },
  },
};
