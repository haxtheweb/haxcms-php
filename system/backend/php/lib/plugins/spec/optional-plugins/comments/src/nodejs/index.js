// Comments (Node). Mirrored in src/php/Plugin.php.
const MODERATORS = ["admin", "editor"];
const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);
const isMod = (user) => !!user && (user.roles || []).some((r) => MODERATORS.includes(r));
const all = async (ctx) => (await ctx.storage.read("comments")) || [];
// Security (storage): a store is read, changed and written as one step (spec/04, storage.update), so two comments sent
// at once are both kept, each with its own id, and the hourly count misses neither
const change = (ctx, id, fn) => ctx.storage.update(id, (stored) => fn(Array.isArray(stored) ? stored : []));
// Security (unpublished): a page that is not published takes no comments and shows none, except to moderators
const hidden = (page, user) => !!page && !!page.metadata && page.metadata.published === false && !isMod(user);

const HOUR = 3600000;
const ROUTE = "x/api/v1/plugins/comments/";
const PAGE_SIZE = 20;
const hostOf = (url) => { const m = /^[a-z][a-z0-9+.-]*:\/\/([^/?#]*)/i.exec(String(url)); return m ? m[1].toLowerCase() : ""; };
// Security (origin): the site's own address, or the address this request was made to. A page on another site can choose
// neither, and a site with no address of its own set still works.
const sameSite = (ctx, req) => {
  const origin = String((req.headers && req.headers.origin) || "");
  return origin === "" || hostOf(origin) === hostOf(ctx.site.url) || hostOf(origin) === String(req.headers.host || "").toLowerCase();
};
// Security (privacy): a visitor never gets the account a comment belongs to
const publicView = (c) => ({ id: c.id, pageId: c.pageId, authorName: c.authorName, body: c.body, at: c.at || null, status: c.status });
/** The last number given out and this hour's count of visitors' comments. */
const metaFrom = (stored) => { const m = stored || {}; return { seq: Number(m.seq) || 0, windowStart: Number(m.windowStart) || 0, count: Number(m.count) || 0 }; };
const metaOf = async (ctx) => metaFrom(await ctx.storage.read("meta"));

export default {
  operations: {
    /**
     * Implements operation commentsScreen.
     *
     * The screen Configure opens: comments waiting for review, or the approved ones, to approve or delete.
     *
     * @param {object} ctx
     * @param {object} req  req.query.show (pending, approved or all) and req.query.page.
     * @returns {Promise<object>}  a screen document (schema/admin-screen.schema.json), or a 403 response.
     */
    async commentsScreen(ctx, req) {
      if (!isMod(ctx.user)) return { status: 403, body: { error: "only editors can moderate" } };
      const q = req.query || {};
      const list = await all(ctx);
      const waiting = list.filter((c) => c.status === "pending").length;
      const show = ["pending", "approved", "all"].includes(q.show) ? q.show : "pending";
      const found = list.filter((c) => show === "all" || c.status === show).reverse();
      const pages = Math.max(1, Math.ceil(found.length / PAGE_SIZE));
      const page = Math.min(pages, Math.max(1, Math.floor(Number(q.page)) || 1));
      const rows = [];
      for (const c of found.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE)) {
        const on = await ctx.entities.get("page", c.pageId);
        rows.push({ id: c.id, name: c.authorName, comment: c.body, page: (on && on.title) || c.pageId, at: c.at || null, status: c.status === "pending" ? "Waiting" : c.status === "approved" ? "Approved" : "Rejected" });
      }
      return {
        title: "Comments",
        query: { show, page },
        blocks: [
          { type: "stats", items: [{ label: "Waiting for review", value: waiting }, { label: "Approved", value: list.filter((c) => c.status === "approved").length }] },
          { type: "filters", fields: [{ property: "show", title: "Show", inputMethod: "select", options: { pending: "Waiting for review", approved: "Approved", all: "All" } }], values: { show } },
          { type: "table", caption: "Comments", columns: [{ key: "name", label: "Name" }, { key: "comment", label: "Comment" }, { key: "page", label: "Page" }, { key: "at", label: "Sent", kind: "time" }, { key: "status", label: "Status" }], rows, rowKey: "id", select: true, empty: show === "pending" ? "Nothing is waiting for review." : "No comments yet.", paging: { page, pageSize: PAGE_SIZE, total: found.length } },
          { type: "actions", items: [
            { id: "approve", label: "Approve", icon: "icons:check", variant: "primary", operation: "commentsReview", body: { do: "approve" }, selection: "required" },
            { id: "delete", label: "Delete", icon: "icons:delete", variant: "danger", operation: "commentsReview", body: { do: "delete" }, selection: "required", confirm: "Delete the checked comments? This cannot be undone." },
          ] },
        ],
      };
    },
    /**
     * Implements operation commentsReview.
     *
     * Approves or deletes the comments an editor checked on the screen.
     *
     * @param {object} ctx
     * @param {object} req  req.body { do: "approve" | "delete", ids }.
     * @returns {Promise<object>}  { changed, message }, or a 403/422 response.
     */
    async commentsReview(ctx, req) {
      if (!isMod(ctx.user)) return { status: 403, body: { error: "only editors can moderate" } };
      const b = req.body || {};
      const ids = (Array.isArray(b.ids) ? b.ids : []).map(String);
      if (!["approve", "delete"].includes(b.do)) return { status: 422, body: { error: "do is approve or delete" } };
      let changed = 0;
      await change(ctx, "comments", (list) => {
        changed = list.filter((c) => ids.includes(c.id)).length;
        return b.do === "delete" ? list.filter((c) => !ids.includes(c.id)) : list.map((c) => (ids.includes(c.id) ? { ...c, status: "approved" } : c));
      });
      return { changed, message: `${changed} ${changed === 1 ? "comment" : "comments"} ${b.do === "delete" ? "deleted" : "approved"}` };
    },
    /**
     * Implements operation commentsList.
     *
     * Lists the comments on a page: approved ones for everyone, plus pending ones for moderators and for their own
     * authors. Visitors are refused when the anonymousRead setting is off, because the operation allows optional
     * auth and leaves the filter to this handler; they never get an author's account id.
     *
     * @param {object} ctx
     * @param {object} req  req.params and req.body of the request.
     * @returns {array|object}  the visible comments, or a 401 response.
     */
    async commentsList(ctx, req) {
      // optional auth: the handler applies the setting-based filter
      if (!ctx.user && !ctx.settings.anonymousRead) return { status: 401, body: { error: "sign in to read comments" } };
      const mod = isMod(ctx.user);
      if (hidden(await ctx.entities.get("page", req.params.pageId), ctx.user)) return [];
      const shown = (await all(ctx)).filter((c) => c.pageId === req.params.pageId && (c.status === "approved" || mod || (ctx.user && c.authorId === ctx.user.id)));
      // Security (privacy): the account a comment belongs to goes to moderators and to its own author, nobody else
      return shown.map((c) => (mod || (ctx.user && c.authorId === ctx.user.id) ? c : publicView(c)));
    },
    /**
     * Implements operation commentsCreate.
     *
     * Adds a comment to a page after firing comments.before.create, so other plugins (such as spam-guard) can hold it
     * as pending, edit it or refuse it. A signed-in person's comment is pending when moderation is on and they are not
     * a moderator. A visitor's needs a name and is always pending, whatever another plugin says.
     * comments.after.create fires once it is stored.
     *
     * @param {object} ctx
     * @param {object} req  req.params, req.headers and req.body { body, name, website } of the request.
     * @returns {object}  the stored comment, or a 401/403/404/422/429 response.
     */
    async commentsCreate(ctx, req) {
      const guest = !ctx.user;
      if (guest && !ctx.settings.guestComments) return { status: 401, body: { error: "sign in to comment" } };
      if (!sameSite(ctx, req)) return { status: 403, body: { error: "Comments can only be sent from this site" } };
      const page = await ctx.entities.get("page", req.params.pageId);
      if (!page || hidden(page, ctx.user)) return { status: 404, body: { error: "no such page" } };
      const b = req.body || {};
      const body = String(b.body || "").trim();
      if (!body || body.length > 2000) return { status: 422, body: { error: "a comment needs 1 to 2000 characters" } };
      const name = guest ? String(b.name || "").replace(/\s+/g, " ").trim() : ctx.user.displayName || ctx.user.name;
      if (guest && (!name || name.length > 60)) return { status: 422, body: { error: "a name needs 1 to 60 characters" } };
      // a field people never see was filled in: answered like any other, and not kept
      if (guest && String(b.website || "") !== "") return { id: null, status: "pending" };
      const now = ctx.now();
      const cap = Number(ctx.settings.maxPerHour) || 0;
      const tooMany = { status: 429, body: { error: "Too many comments in the last hour. Please try again later." } };
      const seen = await metaOf(ctx);
      if (guest && cap > 0 && now - seen.windowStart < HOUR && seen.count >= cap) return tooMany;
      const draft = { pageId: req.params.pageId, authorId: guest ? null : ctx.user.id, authorName: name, body, status: guest || (ctx.settings.moderation && !isMod(ctx.user)) ? "pending" : "approved" };
      // other plugins may hold (status pending), edit or refuse it
      const before = await ctx.hooks.fire("comments.before.create", draft);
      if (before.veto) return { status: before.veto.status || 422, body: { error: before.veto.message } };
      const list = await all(ctx);
      const s = before.subject;
      // Security (moderation): an id is never used twice, so approving or deleting one comment can never reach another
      // the number and the hourly count are taken in one step, so two comments at once get two numbers and both count
      let seq = 0;
      let full = false;
      await ctx.storage.update("meta", (stored) => {
        const meta = metaFrom(stored);
        if (guest) {
          if (now - meta.windowStart >= HOUR) { meta.windowStart = now; meta.count = 0; }
          if (cap > 0 && meta.count >= cap) { full = true; return meta; }
          meta.count += 1;
        }
        meta.seq = Math.max(meta.seq, ...list.map((c) => Number(String(c.id).slice(1)) || 0)) + 1;
        seq = meta.seq;
        return meta;
      });
      if (full) return tooMany;
      const comment = { id: `c${seq}`, pageId: draft.pageId, authorId: draft.authorId, authorName: draft.authorName, body: String(s.body ?? draft.body), status: s.status === "pending" ? "pending" : draft.status, at: new Date(now).toISOString() };
      await change(ctx, "comments", (stored) => [...stored, comment]);
      await ctx.hooks.fire("comments.after.create", comment);
      return guest ? publicView(comment) : comment;
    },
    /**
     * Implements operation commentsModerate.
     *
     * Sets a comment to approved or rejected; only admins and editors may do this.
     *
     * @param {object} ctx
     * @param {object} req  req.params and req.body of the request.
     * @returns {object}  the updated comment, or a 403/404/422 response.
     */
    async commentsModerate(ctx, req) {
      if (!isMod(ctx.user)) return { status: 403, body: { error: "only editors can moderate" } };
      const status = (req.body || {}).status;
      if (!(await all(ctx)).some((x) => x.id === req.params.id)) return { status: 404, body: { error: "not found" } };
      if (!["approved", "rejected"].includes(status)) return { status: 422, body: { error: "status is approved or rejected" } };
      let c = null;
      await change(ctx, "comments", (list) => list.map((x) => (x.id === req.params.id ? (c = { ...x, status }) : x)));
      return c || { status: 404, body: { error: "not found" } };
    },
    /**
     * Implements operation commentsDelete.
     *
     * Deletes a comment when the caller wrote it or is a moderator.
     *
     * @param {object} ctx
     * @param {object} req  req.params and req.body of the request.
     * @returns {object}  { deleted: id }, or a 403/404 response.
     */
    async commentsDelete(ctx, req) {
      const list = await all(ctx);
      const c = list.find((x) => x.id === req.params.id);
      if (!c) return { status: 404, body: { error: "not found" } };
      if (c.authorId !== ctx.user.id && !isMod(ctx.user)) return { status: 403, body: { error: "not your comment" } };
      await change(ctx, "comments", (stored) => stored.filter((x) => x.id !== c.id));
      return { deleted: c.id };
    },
    /**
     * Implements operation commentsRepublish.
     *
     * Lists the pages that still show an erased user's comments in their published copy, so an editor knows what to
     * republish.
     *
     * @param {object} ctx
     * @returns {array}  page ids.
     */
    async commentsRepublish(ctx) {
      return (await ctx.storage.read("republish")) || [];
    },
  },
  contracts: {
    "views.source": {
      /**
       * Implements contract views.source, operation describe.
       *
       * Offers comments as a private source: views shows them only to people who can edit the site.
       *
       * @returns {Promise<object>}  { title, sources }
       */
      describe: async () => ({
        title: "Comments",
        sources: [{
          id: "comments",
          title: "Comments",
          private: true,
          fields: [
            { name: "title", title: "From", type: "text" },
            { name: "comment", title: "Comment", type: "text" },
            { name: "created", title: "Sent", type: "date" },
            { name: "status", title: "Status", type: "text" },
            { name: "page", title: "Page", type: "text" },
            { name: "pageId", title: "On the page", type: "page", show: false },
          ],
        }],
      }),
      /**
       * Implements contract views.source, operation records.
       *
       * Every comment, newest first, waiting ones too. The account it belongs to is not given.
       *
       * @param {object} ctx
       * @returns {Promise<object>}  { records }
       */
      records: async (ctx) => {
        const pages = new Map((await ctx.entities.list("page")).map((p) => [p.id, p.title || p.id]));
        return { records: (await all(ctx)).slice().reverse().map((c) => ({ id: c.id, title: c.authorName || "", comment: c.body, created: c.at || "", status: c.status, page: pages.get(c.pageId) || "", pageId: c.pageId })) };
      },
    },
  },
  hooks: {
    /**
     * Implements hook page.after.delete.
     *
     * Removes the comments of a deleted page so none are left pointing at nothing.
     *
     * @param {object} ctx  ctx.subject: the deleted page.
     * @returns {undefined}
     */
    "page.after.delete": async (ctx) => {
      let gone = 0;
      await change(ctx, "comments", (list) => {
        const keep = list.filter((c) => c.pageId !== ctx.subject.id);
        gone = list.length - keep.length;
        return keep;
      });
      if (gone) ctx.log.info(`removed ${gone} comments with page ${ctx.subject.id}`);
    },
    /**
     * Implements hook render.after.content.
     *
     * Appends the page's approved comments as static HTML when the snapshot setting is on, so published and static
     * copies show them without the API.
     *
     * @param {object} ctx  ctx.subject: the render state (page, content).
     * @returns {object|undefined}  the render state with the comments section, or nothing to leave it alone.
     */
    "render.after.content": async (ctx) => {
      if (!ctx.settings.snapshot || !ctx.subject.page) return;
      const shown = (await all(ctx)).filter((c) => c.pageId === ctx.subject.page.id && c.status === "approved");
      if (!shown.length) return;
      const items = shown.map((c) => `<li><strong>${esc(c.authorName)}</strong> ${esc(c.body)}</li>`).join("");
      ctx.subject.content += `<section class="hax-comments" aria-label="Comments"><h2>Comments</h2><ul>${items}</ul></section>`;
      return ctx.subject;
    },
    /**
     * Implements hook render.after.body.
     *
     * Places comments-mount, which puts the thread and its form at the end of each page as the site's front end draws
     * it. A static copy gets the published comments and no form.
     *
     * @param {object} ctx  ctx.subject: the render context (mode, body).
     * @returns {object|undefined}  the context with the mount added.
     */
    "render.after.body": async (ctx) => {
      const c = ctx.subject;
      if (c.mode === "publish") {
        if (!ctx.settings.snapshot) return;
        c.body.end.push("<comments-mount hidden></comments-mount>");
        return c;
      }
      c.body.end.push(`<comments-mount hidden route="${ROUTE}"${ctx.settings.guestComments ? " guests" : ""}${ctx.settings.anonymousRead ? " can-read" : ""}></comments-mount>`);
      return c;
    },
    /**
     * Implements hook user.before.erase.
     *
     * Records, as a transaction mark, the pages that carry the user's approved comments, while the records still
     * exist.
     *
     * @param {object} ctx  ctx.subject: { userId } of the user being erased.
     * @returns {undefined}
     */
    "user.before.erase": async (ctx) => {
      const pages = (await all(ctx)).filter((c) => c.authorId === ctx.subject.userId && c.status === "approved").map((c) => c.pageId);
      ctx.transaction.marks.commentsPages = [...new Set(pages)];
    },
    /**
     * Implements hook user.after.erase.
     *
     * Adds the marked pages to the republish list, because core already removed the user's comments from the store but
     * the published copies still name them.
     *
     * @param {object} ctx  ctx.subject: { userId, removed } with the records core removed; ctx.transaction.marks from user.before.erase.
     * @returns {undefined}
     */
    "user.after.erase": async (ctx) => {
      if (!ctx.subject.removed["comments.comments"] || !(ctx.transaction.marks.commentsPages || []).length) return;
      await change(ctx, "republish", (stored) => [...new Set([...stored, ...(ctx.transaction.marks.commentsPages || [])])].sort());
      ctx.log.warn("an erased user had comments; republish the listed pages so the published copies drop them");
    },
  },
};
