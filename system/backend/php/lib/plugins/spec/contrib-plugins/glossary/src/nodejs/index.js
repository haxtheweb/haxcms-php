// Glossary (Node). Mirrored in src/php/Plugin.php. Terms render as core's vocab-term element, so the plugin ships no element.
const esc = (s) => String(s ?? "").replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" })[c]);
const rx = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
const norm = (t) => String(t || "").trim().toLowerCase();

export default {
  operations: {
    /**
     * Implements operation glossaryList.
     *
     * Lists the glossary terms in alphabetical order.
     *
     * @param {object} ctx
     * @returns {array}  glossaryTerm records.
     */
    async glossaryList(ctx) {
      // plain string order, not the locale, so both runtimes list the same way
      return (await ctx.entities.list("glossaryTerm")).sort((a, b) => (norm(a.term) < norm(b.term) ? -1 : norm(a.term) > norm(b.term) ? 1 : 0));
    },
    /**
     * Implements operation glossaryCreate.
     *
     * Adds a term with its definition and aliases; the entity hooks refuse duplicates and terms without a definition.
     *
     * @param {object} ctx
     * @param {object} req  req.body { term, definition, aliases }.
     * @returns {object}  the stored term, or a 409/422 response.
     */
    async glossaryCreate(ctx, req) {
      const b = req.body || {};
      const r = await ctx.entities.save("glossaryTerm", { uuid: `term-${norm(b.term).replace(/[^a-z0-9]+/g, "-")}`, term: String(b.term || "").trim(), definition: String(b.definition || "").trim(), aliases: (b.aliases || []).map(String) });
      if (r.veto) return { status: r.veto.status || 409, body: { error: r.veto.message } };
      return r.record;
    },
  },
  hooks: {
    /**
     * Implements hook entity.before.create.
     *
     * Refuses a new glossary term without a definition, or whose name or aliases are already in the glossary. The
     * entity hooks guard the glossary for every writer (this plugin's route, an import, another plugin).
     *
     * @param {object} ctx  ctx.subject: the glossaryTerm record being created.
     * @returns {Promise<object>}  the term, or a veto.
     */
    "entity.before.create": async (ctx) => {
      const t = ctx.subject;
      if (!t.term || !t.definition) return ctx.veto("a term needs a definition", 422);
      const all = await ctx.entities.list("glossaryTerm");
      const names = new Set(all.flatMap((x) => [x.term, ...(x.aliases || [])].map(norm)));
      for (const n of [t.term, ...(t.aliases || [])].map(norm)) if (names.has(n)) return ctx.veto(`"${n}" is already in the glossary`, 409);
      return t;
    },
    /**
     * Implements hook entity.before.update.
     *
     * Refuses a glossary term update that leaves out the term or its definition, for every writer.
     *
     * @param {object} ctx  ctx.subject: the glossaryTerm record as updated; ctx.previous: the stored record.
     * @returns {Promise<object>}  the term, or a veto.
     */
    "entity.before.update": async (ctx) => (ctx.subject.term && ctx.subject.definition ? ctx.subject : ctx.veto("a term needs a definition", 422)),
    /**
     * Implements hook render.after.content.
     *
     * Wraps the first appearance of each term in the page text in core's <vocab-term> with its definition, never
     * inside tags, links, headings or code.
     *
     * @param {object} ctx  ctx.subject: the render state (page, content).
     * @returns {Promise<object|undefined>}  the render state with terms marked, or nothing when the glossary is empty.
     */
    "render.after.content": async (ctx) => {
      const terms = (await ctx.entities.list("glossaryTerm")).flatMap((t) => [t.term, ...(t.aliases || [])].map((name) => ({ name, def: t.definition }))).sort((a, b) => b.name.length - a.name.length);
      if (!terms.length) return;
      const seen = new Set();
      // A tag's attributes may hold < and > inside quotes (HTML serializers, haxcms-php's storage among them, only escape & and
      // " in attribute values), so a tag is matched by skipping quoted strings, not by stopping at the first >.
      const parts = ctx.subject.content.split(/(<(?:[^>"']|"[^"]*"|'[^']*')+>)/);
      let skip = 0;
      for (let i = 0; i < parts.length; i++) {
        const p = parts[i];
        if (p.startsWith("<")) { if (/^<(a|h[1-6]|code|pre|vocab-term)\b/i.test(p)) skip++; else if (/^<\/(a|h[1-6]|code|pre|vocab-term)>/i.test(p)) skip = Math.max(0, skip - 1); continue; }
        if (skip) continue;
        // pieces of this text node; a matched term becomes an object, so a later term never matches inside one
        const pieces = [p];
        for (const t of terms) {
          if (seen.has(norm(t.def))) continue;
          const re = new RegExp(`\\b${rx(t.name)}\\b`, "i");
          for (let j = 0; j < pieces.length; j++) {
            if (typeof pieces[j] !== "string") continue;
            const m = re.exec(pieces[j]);
            if (!m) continue;
            seen.add(norm(t.def));
            const s = pieces[j];
            pieces.splice(j, 1, s.slice(0, m.index), { word: m[0], def: t.def }, s.slice(m.index + m[0].length));
            break;
          }
        }
        // the matched words are page text (already HTML), so only a quote needs escaping to sit in the term attribute
        parts[i] = pieces.map((x) => (typeof x === "string" ? x : `<vocab-term term="${x.word.replace(/"/g, "&quot;")}" information="${esc(x.def)}" popover-mode>${x.word}</vocab-term>`)).join("");
      }
      ctx.subject.content = parts.join("");
      return ctx.subject;
    },
  },
};
