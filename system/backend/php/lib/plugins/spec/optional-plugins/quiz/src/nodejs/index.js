// Quiz (Node). Mirrored in src/php/Plugin.php; both must answer the same.
// Security (answers): which answers are right is kept in the server's own store. The quiz record is public, and nothing a
// visitor can ask for says what is right unless the quiz is set to show it, after they answered.
// Security (results): the server grades. A score, a name or an account in a request is never read; who took a quiz comes from
// the site's sign-in (ctx.visitor), and only people who can edit the site read the results.
import { randomUUID } from "node:crypto";

const DAY = 86400000;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
const NAME = /^f[1-9]\d{0,3}$/;
const NUMBER = /^-?\d{1,12}(\.\d{1,6})?$/;
const WHEN = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{3})?)?Z$/;
const TYPES = ["radio", "checkboxes", "truefalse", "number"];
const PICKED = ["radio", "checkboxes"];
const FROM = ["signed-in", "anonymous"];
const YES = ["showTries", "showOwn", "showPassed", "open"];      // on unless it says otherwise
const NO = ["shuffle", "showRight", "showNotes", "showCorrect"]; // off unless it says otherwise
const EDITED = ["title", "description", "fields", "from", "passMark", "tries", "validDays", "opens", "closes", "submitLabel", "passText", "failText", ...YES, ...NO];
const MAX_QUIZZES = 200;
const MAX_FIELDS = 100;
const MAX_OPTIONS = 30;
const MAX_KEPT = 20000;     // results a site keeps, one for each person and quiz; they are one file
const PAGE = 25;

const bad = (status, error, more = {}) => ({ status, body: { error, ...more } });
// Security (kept nowhere else): what is private is not stored by a browser or anything in between
const fresh200 = (body) => ({ status: 200, headers: { "cache-control": "private, no-store" }, body });
const isObject = (v) => !!v && typeof v === "object" && !Array.isArray(v);
const text = (v) => (typeof v === "string" || typeof v === "number" ? String(v).trim() : "");
const lower = (v) => String(v).toLowerCase();
const size = (v) => [...v].length;
const cut = (v, most) => [...v].slice(0, most).join("");
const isEditor = (user) => !!user && (user.roles || []).some((r) => ["admin", "editor"].includes(r));
/** Plain text: one kind of line break, no control characters. Markup is kept as the text it is. */
const clean = (v) => text(typeof v === "string" ? v.replace(/\r\n?/g, "\n").replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, "") : v);
const isoOf = (ms) => new Date(ms).toISOString();
const notYours = bad(403, "Only site editors can manage quizzes");

// ---- a quiz as it is kept ----
/** A whole number in a setting: what it is, or null when it is not one from least to most. Nothing given is the default. */
function whole(v, least, most, start) {
  const t = text(v);
  if (t === "") return start;
  return /^\d{1,5}$/.test(t) && Number(t) >= least && Number(t) <= most ? Number(t) : null;
}
/** The quiz, cleaned, or a message saying what is wrong with it. Every writer goes through here, and no answer comes out. */
function checked(record) {
  const r = isObject(record) ? record : {};
  const title = clean(r.title);
  if (title === "") return { message: "A quiz needs a title" };
  if (size(title) > 200) return { message: "A title is at most 200 characters" };
  const from = text(r.from) || "signed-in";
  if (!FROM.includes(from)) return { message: "Choose who a quiz is for: signed-in or anonymous" };
  const given = r.fields === undefined || r.fields === null ? [] : r.fields;
  if (!Array.isArray(given) || given.length > MAX_FIELDS) return { message: `A quiz has at most ${MAX_FIELDS} questions` };
  let next = Number.isInteger(r.next) && r.next > 0 && r.next < 10000 ? r.next : 1;
  for (const f of given) if (isObject(f) && NAME.test(text(f.name))) next = Math.max(next, Number(text(f.name).slice(1)) + 1);
  const fields = [];
  for (const f of given) {
    const type = text(f && f.type);
    if (!TYPES.includes(type)) return { message: "Choose what kind of answer each question takes" };
    const label = clean(f.label);
    if (label === "") return { message: "Every question needs its words" };
    if (size(label) > 1000) return { message: "A question is at most 1000 characters" };
    const points = whole(f.points, 1, 100, 1);
    if (points === null) return { message: `"${cut(label, 60)}" can be worth 1 to 100 points` };
    const field = { name: NAME.test(text(f.name)) ? text(f.name) : `f${next++}`, type, label, help: cut(clean(f.help), 500), points };
    if (fields.some((x) => x.name === field.name)) return { message: "Two questions have the same name" };
    if (PICKED.includes(type)) {
      const options = [...new Set((Array.isArray(f.options) ? f.options : []).map(clean).filter((o) => o !== ""))];
      if (options.length < 2) return { message: `"${cut(label, 60)}" needs at least two choices` };
      if (options.length > MAX_OPTIONS || options.some((o) => size(o) > 500)) return { message: `"${cut(label, 60)}" can have ${MAX_OPTIONS} choices of 500 characters` };
      field.options = options;
    }
    fields.push(field);
  }
  const passMark = whole(r.passMark, 0, 100, 75);
  if (passMark === null) return { message: "A passing score is 0 to 100" };
  const tries = whole(r.tries, 0, 100, 0);
  if (tries === null) return { message: "Attempts are a whole number up to 100, or 0 for no limit" };
  const validDays = whole(r.validDays, 0, 3650, 0);
  if (validDays === null) return { message: "Days a pass lasts is a whole number up to 3650, or 0 for always" };
  const when = {};
  for (const k of ["opens", "closes"]) {
    const v = text(r[k]);
    if (v !== "" && (!WHEN.test(v) || Number.isNaN(Date.parse(v)))) return { message: "Write a date and time like 2027-01-15T14:00Z" };
    when[k] = v === "" ? "" : isoOf(Date.parse(v));
  }
  if (when.opens !== "" && when.closes !== "" && when.closes <= when.opens) return { message: "A quiz closes after it opens" };
  const quiz = { uuid: text(r.uuid), title, description: cut(clean(r.description), 2000), fields, from, passMark, tries, validDays, ...when, submitLabel: cut(clean(r.submitLabel), 60), passText: cut(clean(r.passText), 2000), failText: cut(clean(r.failText), 2000) };
  for (const k of YES) quiz[k] = r[k] !== false;
  for (const k of NO) quiz[k] = r[k] === true;
  return { quiz: { ...quiz, version: Number.isInteger(r.version) && r.version > 0 ? r.version : 1, next } };
}

// ---- which answers are right ----
/** A correct answer as it is kept: something the question can be answered with, or null while there is none. */
function rightOf(field, given) {
  if (field.type === "checkboxes") {
    const picked = (Array.isArray(given) ? given : []).map(clean);
    const right = field.options.filter((o) => picked.includes(o));
    return right.length ? right : null;
  }
  const value = clean(typeof given === "boolean" ? String(given) : given);
  if (field.type === "radio") return field.options.includes(value) ? value : null;
  if (field.type === "truefalse") return ["true", "false"].includes(value) ? value : null;
  return NUMBER.test(value) ? Number(value) : null;
}
/** The key for a quiz's questions: what was sent with them, else what is kept already. */
function keyFor(quiz, given, kept) {
  const key = {};
  quiz.fields.forEach((f, at) => {
    const sent = Array.isArray(given) && isObject(given[at]) ? given[at] : {};
    const old = isObject(kept[f.name]) ? kept[f.name] : {};
    key[f.name] = { right: rightOf(f, sent.right !== undefined ? sent.right : old.right), note: cut(clean(sent.note !== undefined ? sent.note : old.note), 2000) };
  });
  return key;
}
const keysOf = async (ctx) => { const k = await ctx.storage.read("keys"); return isObject(k) ? k : {}; };
const keyOf = (keys, uuid) => (Object.hasOwn(keys, uuid) && isObject(keys[uuid]) ? keys[uuid] : {});
const hasRight = (key, f) => isObject(key[f.name]) && key[f.name].right !== null && key[f.name].right !== undefined;
/** A quiz can be taken once it has questions and each has a correct answer. */
const isReady = (quiz, key) => quiz.fields.length > 0 && quiz.fields.every((f) => hasRight(key, f));
/** A quiz for the person who edits it: with its answers. */
const withKey = (quiz, key) => ({ ...quiz, fields: quiz.fields.map((f) => ({ ...f, right: hasRight(key, f) ? key[f.name].right : f.type === "checkboxes" ? [] : "", note: isObject(key[f.name]) ? text(key[f.name].note) : "" })), unanswered: quiz.fields.filter((f) => !hasRight(key, f)).length });

/** The quiz with this uuid, or null. */
async function find(ctx, id) {
  const uuid = lower(text(id));
  const record = UUID.test(uuid) ? await ctx.entities.get("quiz", uuid) : null;
  return record ? checked(record).quiz || null : null;
}
/** Every quiz there is, by title. */
async function allQuizzes(ctx) {
  const out = (await ctx.entities.list("quiz")).map((r) => checked(r).quiz).filter(Boolean);
  const key = (q) => lower(q.title);
  return out.sort((a, b) => (key(a) < key(b) ? -1 : key(a) > key(b) ? 1 : a.uuid < b.uuid ? -1 : 1));
}
/** What a result depends on: when it changes, the quiz is another version. */
const graded = (quiz, key) => JSON.stringify([quiz.passMark, quiz.fields.map((f) => [f.name, f.type, f.label, f.options || [], f.points, hasRight(key, f) ? key[f.name].right : null])]);
/** Save what a request sent on top of what is there: the questions in the record, the answers in the server's store. */
async function save(ctx, base, kept, body) {
  const sent = isObject(body) ? body : {};
  const next = { ...base };
  for (const k of EDITED) if (sent[k] !== undefined) next[k] = sent[k];
  const { quiz, message } = checked(next);
  if (!quiz) return bad(422, message);
  const key = keyFor(quiz, sent.fields, kept);
  const before = base.version ? checked(base).quiz : null;
  if (before && graded(before, kept) !== graded(quiz, key)) quiz.version = before.version + 1;
  const r = await ctx.entities.save("quiz", quiz);
  if (r.veto) return bad(r.veto.status || 409, r.veto.message);
  if (r.conflict) return bad(409, "Someone else changed this quiz; open it again");
  await ctx.storage.update("keys", (now) => ({ ...(isObject(now) ? now : {}), [quiz.uuid]: key }));
  return fresh200({ quiz: withKey(checked(r.record).quiz, key) });
}
const isPrivate = async (ctx) => { const site = (await ctx.entities.get("site")) || {}; const v = site.metadata && site.metadata.site && site.metadata.site.settings && site.metadata.site.settings.private; return v === true || v === "true"; };
/** The quiz a page may show: none on a private site to someone nobody has signed in. */
const forPage = async (ctx, id) => (!ctx.user && !ctx.visitor && (await isPrivate(ctx)) ? null : find(ctx, id));
/** The uuids a page's content embeds. */
const embedded = (content) => (String(content || "").includes("<quiz-form") ? [...String(content).matchAll(/<quiz-form\b[^>]*?\squiz=["']?([0-9a-fA-F]{8}-[0-9a-fA-F-]{27})/g)].map((m) => lower(m[1])) : []);

// ---- how people did ----
const listOf = (stored) => (Array.isArray(stored) ? stored.filter(isObject) : []);
const idOf = (quiz, account) => `${quiz.uuid}:${account}`;
/** When a pass runs out, or "" when it does not. The quiz's setting counts for passes it already gave. */
const untilOf = (s, quiz) => (s.passed && quiz.validDays > 0 ? isoOf(Date.parse(s.passedAt) + quiz.validDays * DAY) : "");
const isOver = (s, quiz, now) => { const until = untilOf(s, quiz); return until !== "" && Date.parse(until) <= now; };
const statusOf = (s, quiz, now) => (!s.passed ? "Not passed" : isOver(s, quiz, now) ? "Expired" : "Passed");
/** Whether it takes answers now. */
const isOpen = (quiz, now) => quiz.open && (quiz.opens === "" || Date.parse(quiz.opens) <= now) && (quiz.closes === "" || Date.parse(quiz.closes) > now);
/** How many attempts count: a pass that ran out starts them again. */
const usedOf = (s, quiz, now) => (!s || isOver(s, quiz, now) ? 0 : s.tries);
/** What someone is told about their own result. */
const mineOf = (s, quiz, now) => ({ status: statusOf(s, quiz, now), score: s.score, passedAt: s.passedAt, until: untilOf(s, quiz), used: usedOf(s, quiz, now) });

/** One answer: its value, or what is wrong with it as a word the block has a sentence for. */
function valueOf(field, given) {
  if (field.type === "checkboxes") {
    if (given === undefined || given === null || (Array.isArray(given) && !given.length)) return { problem: "required" };
    if (!Array.isArray(given) || given.length > MAX_OPTIONS || given.some((v) => !field.options.includes(clean(v)))) return { problem: "invalid" };
    const picked = given.map(clean);
    return { value: field.options.filter((o) => picked.includes(o)) };
  }
  const value = clean(typeof given === "boolean" ? String(given) : given);
  if (value === "") return { problem: "required" };
  if (field.type === "number") return NUMBER.test(value) ? { value: Number(value) } : { problem: "number" };
  return (field.type === "truefalse" ? ["true", "false"] : field.options).includes(value) ? { value } : { problem: "invalid" };
}
const same = (a, b) => (Array.isArray(a) ? a.length === b.length && a.every((v, at) => v === b[at]) : a === b);
/** The host part of an Origin header or of the site's address. */
const hostOf = (url) => { const m = /^[a-z][a-z0-9+.-]*:\/\/([^/?#]*)/i.exec(String(url)); return m ? lower(m[1]) : ""; };
const newest = (list) => list.map((s, at) => ({ s, at })).sort((a, b) => (a.s.at < b.s.at ? 1 : a.s.at > b.s.at ? -1 : b.at - a.at)).map((x) => x.s);
/** entity.before.*: any writer's quiz is held to the same rules, and loses any answer sent with it. */
const guard = (ctx) => { const { quiz, message } = checked(ctx.subject); return quiz ? { ...ctx.subject, ...quiz } : ctx.veto(message, 422); };

export default {
  operations: {
    /**
     * Implements operation quizList.
     *
     * Every quiz by title with its answers, for the person who edits it, and how many people took and passed each.
     *
     * @param {object} ctx
     * @returns {Promise<object>}  { quizzes, kept, most, knowsVisitors }, or a 403
     */
    async quizList(ctx) {
      if (!isEditor(ctx.user)) return notYours;
      const keys = await keysOf(ctx);
      const list = listOf(await ctx.storage.read("records"));
      const now = ctx.now();
      const quizzes = (await allQuizzes(ctx)).map((q) => {
        const its = list.filter((s) => s.quiz === q.uuid);
        return { ...withKey(q, keyOf(keys, q.uuid)), results: its.length, passed: its.filter((s) => statusOf(s, q, now) === "Passed").length };
      });
      return fresh200({ quizzes, kept: list.length, most: MAX_KEPT, knowsVisitors: ctx.site.knowsVisitors === true });
    },
    /**
     * Implements operation quizGet.
     *
     * One quiz with its answers, and the pages that show it, so someone about to delete it knows where it is used.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id
     * @returns {Promise<object>}  { quiz, pages: [{ id, title }] }, a 403 or a 404
     */
    async quizGet(ctx, req) {
      if (!isEditor(ctx.user)) return notYours;
      const quiz = await find(ctx, req.params.id);
      if (!quiz) return bad(404, "No such quiz");
      const pages = (await ctx.entities.list("page")).filter((p) => embedded(p.content).includes(quiz.uuid)).map((p) => ({ id: p.id, title: text(p.title) || p.id }));
      return fresh200({ quiz: withKey(quiz, keyOf(await keysOf(ctx), quiz.uuid)), pages });
    },
    /**
     * Implements operation quizCreate.
     *
     * Saves a new quiz after checking it. Its answers go to the server's own store.
     *
     * @param {object} ctx
     * @param {object} req  req.body: the quiz
     * @returns {Promise<object>}  { quiz }, a 403, or a 422 saying what is wrong
     */
    async quizCreate(ctx, req) {
      if (!isEditor(ctx.user)) return notYours;
      if ((await ctx.entities.list("quiz")).length >= MAX_QUIZZES) return bad(422, `A site keeps at most ${MAX_QUIZZES} quizzes`);
      return save(ctx, { uuid: randomUUID() }, {}, req.body);
    },
    /**
     * Implements operation quizUpdate.
     *
     * Changes a quiz; every page that shows it follows. When what is graded changes it becomes another version, and results already kept stay as they are.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.body: the fields that change
     * @returns {Promise<object>}  { quiz }, a 403, a 404 or a 422
     */
    async quizUpdate(ctx, req) {
      if (!isEditor(ctx.user)) return notYours;
      const quiz = await find(ctx, req.params.id);
      if (!quiz) return bad(404, "No such quiz");
      return save(ctx, quiz, keyOf(await keysOf(ctx), quiz.uuid), req.body);
    },
    /**
     * Implements operation quizDelete.
     *
     * Deletes a quiz, its answers and every result it has. Pages that show it then show visitors nothing in its place.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id
     * @returns {Promise<object>}  { deleted }, a 403 or a 404
     */
    async quizDelete(ctx, req) {
      if (!isEditor(ctx.user)) return notYours;
      const quiz = await find(ctx, req.params.id);
      if (!quiz) return bad(404, "No such quiz");
      const r = await ctx.entities.delete("quiz", quiz.uuid);
      return r && r.veto ? bad(r.veto.status || 409, r.veto.message) : { deleted: quiz.uuid };
    },
    /**
     * Implements operation quizCopy.
     *
     * Saves a quiz and its answers under a new uuid. Results stay with the original.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.body.title: its name, else the original's with (copy)
     * @returns {Promise<object>}  { quiz }, a 403 or a 404
     */
    async quizCopy(ctx, req) {
      if (!isEditor(ctx.user)) return notYours;
      const from = await find(ctx, req.params.id);
      if (!from) return bad(404, "No such quiz");
      const { version, ...quiz } = from;
      void version;
      return save(ctx, { ...quiz, uuid: randomUUID(), title: text(req.body && req.body.title) || `${cut(from.title, 190)} (copy)` }, keyOf(await keysOf(ctx), from.uuid), {});
    },
    /**
     * Implements operation quizShow.
     *
     * What a page needs to draw a quiz, and how the person signed in did on it. The questions come only when it can be taken; which answers are right never does.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id
     * @returns {Promise<object>}  { quiz }, or a 404
     */
    async quizShow(ctx, req) {
      const quiz = await forPage(ctx, req.params.id);
      if (!quiz) return bad(404, "Nothing to show");
      const now = ctx.now();
      const { uuid, title, description, from, passMark, tries, showTries, shuffle, submitLabel, opens, closes } = quiz;
      const signIn = from === "signed-in" && !ctx.visitor;
      const ready = isReady(quiz, keyOf(await keysOf(ctx), uuid));
      const open = isOpen(quiz, now);
      const kept = from === "signed-in" && !signIn ? listOf(await ctx.storage.read("records")).find((s) => s.id === idOf(quiz, ctx.visitor.id)) : null;
      const used = usedOf(kept, quiz, now);
      const spent = tries > 0 && used >= tries;
      return { quiz: { uuid, title, description, fields: open && ready && !signIn && !spent ? quiz.fields : [], from, passMark, tries, showTries, shuffle, submitLabel, opens, closes, open, ready, spent, ...(from !== "signed-in" ? {} : signIn ? { signIn } : { sentAs: ctx.visitor.displayName, used, ...(kept && quiz.showPassed && kept.passed ? { mine: mineOf(kept, quiz, now) } : {}) }) } };
    },
    /**
     * Implements operation quizAnswer.
     *
     * Grades one attempt and, for a quiz for the person signed in, keeps how it went: one record for each person and quiz. A pass that still counts is never lost to a later attempt. What someone is told afterwards is what the quiz is set to show.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.body: { values }
     * @returns {Promise<object>}  { result }, or 401, 403, 404, 409, 422 or 503
     */
    async quizAnswer(ctx, req) {
      const b = isObject(req.body) ? req.body : {};
      const headers = req.headers || {};
      // Security (origin): another site can't post here from someone's browser
      const origin = hostOf(headers.origin || "");
      if (text(headers.origin) !== "" && origin !== hostOf(ctx.site.url) && origin !== lower(headers.host || "")) return bad(403, "Cross-origin request denied");
      const quiz = await forPage(ctx, req.params.id);
      if (!quiz) return bad(404, "This quiz is no longer here");
      const now = ctx.now();
      if (!isOpen(quiz, now)) return bad(409, "This quiz is closed");
      if (quiz.from === "signed-in" && !ctx.visitor) return bad(401, "unauthorized", { code: "SIGN_IN_REQUIRED" });
      const key = keyOf(await keysOf(ctx), quiz.uuid);
      if (!isReady(quiz, key)) return bad(409, "This quiz is not ready yet");
      const given = isObject(b.values) ? b.values : {};
      const problems = {};
      const values = {};
      for (const f of quiz.fields) {
        const { value, problem } = valueOf(f, Object.hasOwn(given, f.name) ? given[f.name] : undefined);
        if (problem) problems[f.name] = problem;
        else values[f.name] = value;
      }
      if (Object.keys(problems).length) return bad(422, "Some answers need another look", { problems });
      let points = 0;
      let of = 0;
      const questions = quiz.fields.map((f) => {
        const { right, note } = key[f.name];
        const good = same(values[f.name], right);
        of += f.points;
        if (good) points += f.points;
        return { name: f.name, ...(quiz.showRight ? { right: good } : {}), ...(quiz.showNotes && text(note) !== "" ? { note } : {}), ...(quiz.showCorrect ? { answer: right } : {}) };
      });
      const passed = points * 100 >= quiz.passMark * of;
      const score = Math.floor((points * 100) / of);
      let mine = null;
      if (quiz.from === "signed-in") {
        const id = idOf(quiz, ctx.visitor.id);
        let refused = null;
        await ctx.storage.update("records", (stored) => {
          const list = listOf(stored);
          const at = list.findIndex((s) => s.id === id);
          const old = at < 0 ? null : list[at];
          const used = usedOf(old, quiz, now);
          if (quiz.tries > 0 && used >= quiz.tries) { refused = bad(409, "You have no attempts left"); return list; }
          if (!old && list.length >= MAX_KEPT) { refused = bad(503, "This quiz can't take any more results right now. Please try again later."); return list; }
          // a pass that ran out is over: what comes after it starts again
          const over = !!old && isOver(old, quiz, now);
          const had = !!old && old.passed && !over;
          // the first pass keeps its date, unless passes run out: then a new one starts the days again
          const passedAt = passed ? (had && quiz.validDays === 0 ? old.passedAt : isoOf(now)) : had ? old.passedAt : "";
          const item = { id, quiz: quiz.uuid, account: ctx.visitor.id, name: ctx.visitor.displayName, tries: used + 1, score: old && !over ? Math.max(old.score, score) : score, passed: passed || had, passedAt, at: isoOf(now), version: passed || !old ? quiz.version : old.version };
          mine = mineOf(item, quiz, now);
          return old ? list.map((s, i) => (i === at ? item : s)) : [...list, item];
        });
        if (refused) return refused;
      }
      return fresh200({ result: { score, points, of, passed, message: passed ? quiz.passText : quiz.failText, showOwn: quiz.showOwn, questions, ...(mine ? { used: mine.used, spent: quiz.tries > 0 && mine.used >= quiz.tries, until: mine.until } : {}) } });
    },
    /**
     * Implements operation quizResults.
     *
     * Who took a quiz and how it went, the latest first, a page at a time.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.query: { q, page }
     * @returns {Promise<object>}  { quiz, items, total, page, pageSize }, a 403 or a 404
     */
    async quizResults(ctx, req) {
      if (!isEditor(ctx.user)) return bad(403, "Only site editors can read quiz results");
      const quiz = await find(ctx, req.params.id);
      if (!quiz) return bad(404, "No such quiz");
      const q = isObject(req.query) ? req.query : {};
      const words = cut(lower(text(q.q)), 200).split(/\s+/).filter(Boolean);
      const page = /^[1-9]\d{0,5}$/.test(text(q.page)) ? Number(text(q.page)) : 1;
      const now = ctx.now();
      const found = newest(listOf(await ctx.storage.read("records")).filter((s) => { const hay = lower(`${s.name} ${s.account}`); return s.quiz === quiz.uuid && words.every((w) => hay.includes(w)); }));
      return fresh200({ quiz: { uuid: quiz.uuid, title: quiz.title }, items: found.slice((page - 1) * PAGE, page * PAGE).map((s) => ({ ...s, status: statusOf(s, quiz, now), until: untilOf(s, quiz) })), total: found.length, page, pageSize: PAGE });
    },
    /**
     * Implements operation quizResultsDelete.
     *
     * Deletes results for good: the ones named, or with account every result that person has. Someone whose result is deleted can start again.
     *
     * @param {object} ctx
     * @param {object} req  req.body: { ids } or { account }
     * @returns {Promise<object>}  { deleted }, a 403 or a 422
     */
    async quizResultsDelete(ctx, req) {
      if (!isEditor(ctx.user)) return bad(403, "Only site editors can read quiz results");
      const b = isObject(req.body) ? req.body : {};
      const ids = new Set((Array.isArray(b.ids) ? b.ids : []).map(text));
      const account = text(b.account);
      if (!ids.size && account === "") return bad(422, "Say which results to delete");
      let deleted = 0;
      await ctx.storage.update("records", (stored) => {
        const list = listOf(stored);
        const left = list.filter((s) => !ids.has(s.id) && (account === "" || s.account !== account));
        deleted = list.length - left.length;
        return left;
      });
      return { deleted };
    },
  },
  contracts: {
    "views.source": {
      /**
       * Implements contract views.source, operation describe.
       *
       * Offers every result as one private source, and each quiz's as one of its own.
       *
       * @param {object} ctx
       * @returns {Promise<object>}  { title, sources }
       */
      describe: async (ctx) => {
        const fields = [{ name: "title", title: "Name", type: "text" }, { name: "account", title: "Account", type: "text" }, { name: "quiz", title: "Quiz", type: "text" }, { name: "status", title: "Result", type: "text" }, { name: "score", title: "Score", type: "number" }, { name: "passed", title: "Passed on", type: "date" }, { name: "until", title: "Good until", type: "date" }, { name: "attempts", title: "Attempts", type: "number" }, { name: "latest", title: "Latest attempt", type: "date" }];
        return { title: "Quiz", sources: [{ id: "results", title: "Quiz results", private: true, fields }, ...(await allQuizzes(ctx)).map((q) => ({ id: `q-${q.uuid}`, title: `Quiz: ${cut(q.title, 100)}`, private: true, fields }))] };
      },
      /**
       * Implements contract views.source, operation records.
       *
       * How people did, the latest first. Views shows it only to people who can edit the site.
       *
       * @param {object} ctx
       * @param {object} input  { source }
       * @returns {Promise<object>}  { records }
       */
      records: async (ctx, input) => {
        const source = text(input && input.source);
        const byId = new Map((await allQuizzes(ctx)).map((q) => [q.uuid, q]));
        const now = ctx.now();
        return { records: newest(listOf(await ctx.storage.read("records"))).filter((s) => byId.has(s.quiz) && (source === "results" || source === `q-${s.quiz}`)).map((s) => { const q = byId.get(s.quiz); return { id: s.id, title: s.name, account: s.account, quiz: q.title, status: statusOf(s, q, now), score: s.score, passed: s.passedAt, until: untilOf(s, q), attempts: s.tries, latest: s.at }; }) };
      },
    },
  },
  hooks: {
    /**
     * Implements hook entity.before.create.
     *
     * Holds every new quiz to the same rules, whoever writes it, and keeps answers out of the public record.
     *
     * @param {object} ctx  ctx.subject: the quiz
     * @returns {Promise<object>}  the quiz, cleaned
     */
    "entity.before.create": async (ctx) => guard(ctx),
    /**
     * Implements hook entity.before.update.
     *
     * Holds a changed quiz to the same rules as a new one.
     *
     * @param {object} ctx  ctx.subject: the quiz
     * @returns {Promise<object>}  the quiz, cleaned
     */
    "entity.before.update": async (ctx) => guard(ctx),
    /**
     * Implements hook entity.after.delete.
     *
     * Deletes the quiz's answers and results with it.
     *
     * @param {object} ctx  ctx.subject: the deleted quiz
     * @returns {Promise<void>}
     */
    "entity.after.delete": async (ctx) => {
      const { uuid } = ctx.subject;
      await ctx.storage.update("keys", (now) => { const { [uuid]: _gone, ...left } = isObject(now) ? now : {}; return left; });
      await ctx.storage.update("records", (stored) => listOf(stored).filter((s) => s.quiz !== uuid));
    },
  },
};
