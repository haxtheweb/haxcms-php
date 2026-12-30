// Glossary (Node). Mirrored in src/php/Plugin.php. Terms render as core's vocab-term element, so the plugin ships no element.
const esc = (s) => String(s ?? "").replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" })[c]);
const rx = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
const norm = (t) => String(t || "").trim().toLowerCase();
const text = (v) => (typeof v === "string" ? v.trim() : "");
const byName = (a, b) => (norm(a.term) < norm(b.term) ? -1 : norm(a.term) > norm(b.term) ? 1 : 0);
const PAGE_SIZE = 25;
// the most a term, its other names and its definition hold, in characters
const MAX = { term: 200, aliases: 1000, definition: 2000 };

/**
 * An id no term has yet, so adding never replaces one: a name in use is then refused as a duplicate, and names that
 * read the same in an id (C++ and C#) each get a record. Letters outside a-z are written as their code points.
 */
async function newId(ctx, term) {
  const base = `term-${[...norm(term)].map((c) => (c.codePointAt(0) > 127 ? `u${c.codePointAt(0).toString(16)}` : c)).join("").replace(/[^a-z0-9]+/g, "-")}`;
  const taken = new Set((await ctx.entities.list("glossaryTerm")).map((t) => t.uuid));
  let id = base;
  for (let n = 2; taken.has(id); n++) id = `${base}-${n}`;
  return id;
}

/** the names of a term: itself, then its aliases */
const namesOf = (t) => [t.term, ...(t.aliases || [])];

/** the first name of `t` that another term already has, or "" */
function takenName(t, all) {
  const names = new Set(all.filter((x) => x.uuid !== t.uuid).flatMap((x) => namesOf(x).map(norm)));
  return namesOf(t).map(norm).find((n) => names.has(n)) || "";
}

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
      return (await ctx.entities.list("glossaryTerm")).sort(byName);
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
      const r = await ctx.entities.save("glossaryTerm", { uuid: await newId(ctx, b.term), term: String(b.term || "").trim(), definition: String(b.definition || "").trim(), aliases: (b.aliases || []).map(String) });
      if (r.veto) return { status: r.veto.status || 409, body: { error: r.veto.message } };
      return r.record;
    },
    /**
     * Implements operation glossaryScreen.
     *
     * The plugin's screen in Site Settings: a form that adds a term, or changes the one whose Edit was pressed, and
     * every term in alphabetical order with its definition.
     *
     * @param {object} ctx
     * @param {object} req  req.query { page, edit: a term's uuid }.
     * @returns {Promise<object>}  the screen document (spec/07 7.1a).
     */
    async glossaryScreen(ctx, req) {
      const q = req.query || {};
      const all = (await ctx.entities.list("glossaryTerm")).sort(byName);
      const editing = all.find((t) => t.uuid === String(q.edit || "")) || null;
      const page = Math.min(Math.max(1, Math.trunc(Number(q.page)) || 1), Math.max(1, Math.ceil(all.length / PAGE_SIZE)));
      return {
        title: "Glossary",
        description: "Each term is explained where it first appears on a page.",
        query: { page, ...(editing ? { edit: editing.uuid } : {}) },
        blocks: [
          {
            type: "form",
            id: editing ? "edit" : "add",
            title: editing ? `Edit ${editing.term}` : "Add a term",
            fields: [
              { property: "term", title: "Term", inputMethod: "textfield", required: true },
              { property: "definition", title: "Definition", inputMethod: "textarea", required: true },
              { property: "aliases", title: "Other names", description: "Separated by commas, such as APIs. Each one gets the same definition", inputMethod: "textfield" },
            ],
            values: editing ? { term: editing.term, definition: editing.definition, aliases: (editing.aliases || []).join(", ") } : { term: "", definition: "", aliases: "" },
            body: editing ? { uuid: editing.uuid } : {},
            operation: "glossarySave",
            label: editing ? "Save term" : "Add term",
            icon: editing ? "icons:check" : "icons:add",
            ...(editing ? { param: "edit" } : {}),
          },
          {
            type: "table",
            caption: "Terms",
            columns: [{ key: "term", label: "Term" }, { key: "definition", label: "Definition" }, { key: "aliases", label: "Other names" }],
            rows: all.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE).map((t) => ({ uuid: t.uuid, term: t.term, definition: t.definition, aliases: (t.aliases || []).join(", ") })),
            rowKey: "uuid",
            select: true,
            rowAction: { label: "Edit", icon: "icons:create", param: "edit" },
            empty: "No terms yet. Add the first one above.",
            paging: { page, pageSize: PAGE_SIZE, total: all.length },
          },
          { type: "actions", items: [{ id: "delete", label: "Delete terms", icon: "icons:delete", variant: "danger", operation: "glossaryDelete", selection: "required", confirm: "Delete the checked terms? Pages stop explaining them." }] },
        ],
      };
    },
    /**
     * Implements operation glossarySave.
     *
     * Adds a term from the screen's form, or changes the one whose uuid is given.
     *
     * @param {object} ctx
     * @param {object} req  req.body { term, definition, aliases: names separated by commas, uuid? }.
     * @returns {Promise<object>}  { term, message }, or a 404/409/422 response.
     */
    async glossarySave(ctx, req) {
      const b = req.body || {};
      const bad = (status, error) => ({ status, body: { error } });
      const uuid = text(b.uuid);
      const saved = uuid ? await ctx.entities.get("glossaryTerm", uuid) : null;
      if (uuid && !saved) return bad(404, "That term is not in the glossary any more");
      for (const [key, max] of Object.entries(MAX)) if ([...text(b[key])].length > max) return bad(422, `The ${key === "aliases" ? "other names are" : `${key} is`} longer than ${max} characters`);
      const aliases = [...new Set(text(b.aliases).split(",").map((a) => a.trim()).filter((a) => a !== ""))];
      const r = await ctx.entities.save("glossaryTerm", { ...(saved || {}), uuid: uuid || await newId(ctx, b.term), term: text(b.term), definition: text(b.definition), aliases });
      if (r.veto) return bad(r.veto.status || 409, r.veto.message);
      return { term: r.record, message: uuid ? "Term saved" : "Term added" };
    },
    /**
     * Implements operation glossaryDelete.
     *
     * Deletes the terms checked on the screen.
     *
     * @param {object} ctx
     * @param {object} req  req.body.ids: the uuids of the terms.
     * @returns {Promise<object>}  { deleted, message }.
     */
    async glossaryDelete(ctx, req) {
      const ids = Array.isArray(req.body && req.body.ids) ? req.body.ids.map(String) : [];
      let deleted = 0;
      for (const t of await ctx.entities.list("glossaryTerm")) {
        if (!ids.includes(t.uuid)) continue;
        const r = await ctx.entities.delete("glossaryTerm", t.uuid);
        if (!r || !r.veto) deleted++;
      }
      return { deleted, message: `Deleted ${deleted} ${deleted === 1 ? "term" : "terms"}` };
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
      const taken = takenName(t, await ctx.entities.list("glossaryTerm"));
      return taken ? ctx.veto(`"${taken}" is already in the glossary`, 409) : t;
    },
    /**
     * Implements hook entity.before.update.
     *
     * Refuses a glossary term update that leaves out the term or its definition, or that takes a name another term has, for every writer.
     *
     * @param {object} ctx  ctx.subject: the glossaryTerm record as updated; ctx.previous: the stored record.
     * @returns {Promise<object>}  the term, or a veto.
     */
    "entity.before.update": async (ctx) => {
      const t = ctx.subject;
      if (!t.term || !t.definition) return ctx.veto("a term needs a definition", 422);
      const taken = takenName(t, await ctx.entities.list("glossaryTerm"));
      return taken ? ctx.veto(`"${taken}" is already in the glossary`, 409) : t;
    },
    /**
     * Implements hook render.after.body.
     *
     * Places glossary-mount, which explains the terms on each page as the site's front end draws it: what the server
     * put in the content is replaced by then. Nothing is placed while the glossary is empty.
     *
     * @param {object} ctx  ctx.subject: the render context (body).
     * @returns {Promise<object|undefined>}  the context with the mount added.
     */
    "render.after.body": async (ctx) => {
      const terms = (await ctx.entities.list("glossaryTerm")).sort(byName).map((t) => ({ names: namesOf(t), definition: t.definition }));
      if (!terms.length) return;
      ctx.subject.body.end.push(`<glossary-mount hidden data-terms="${esc(JSON.stringify(terms))}"></glossary-mount>`);
      return ctx.subject;
    },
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
