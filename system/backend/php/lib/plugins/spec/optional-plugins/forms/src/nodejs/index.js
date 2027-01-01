// Forms (Node). Mirrored in src/php/Plugin.php; both must answer the same.
// Security (anonymous): no address or browser is read from a request anywhere in this file. What is kept is what the person
// typed, when, and on which page. Who is visiting (ctx.visitor) opens a private site's forms, and is kept only by a form
// that is from the person signed in, which says so on the page.
import { createHash, createHmac, randomBytes, randomUUID, timingSafeEqual } from "node:crypto";
import { COUNTED, SILENT, TESTS, reckon, walk } from "../../frontend/dist/logic.js";

const HOUR = 3600000;
const DAY = 86400000;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
const NAME = /^f[1-9]\d{0,3}$/;
const NUMBER = /^-?\d{1,12}(\.\d{1,6})?$/;
const EMAIL = /^[^\s@<>()",;:\\[\]]{1,64}@[a-z0-9-]{1,63}(\.[a-z0-9-]{1,63}){1,8}$/i;
const CHECK = /^(\d{13,15})\.([0-9a-f]{32})\.([0-9a-f]{64}):(\d{1,12})$/;
// how long an answer to each type can be
const LONGEST = { text: 1000, email: 254, textarea: 10000, select: 200, radio: 200, checkbox: 5, number: 20, date: 10, calculation: 20 };
// what can be answered, and the page break, which can't
const KEPT = Object.keys(LONGEST);
const TYPES = [...KEPT, "step"];
const FROM = ["contact", "anonymous", "signed-in"];
const EDITED = ["title", "description", "fields", "from", "submitLabel", "confirmation", "open", "keepDays"];
const MAX_FORMS = 200;
const MAX_FIELDS = 60;
const MAX_OPTIONS = 100;
const MAX_RULES = 20;       // in one list; a group in it has its own
const MAX_KEPT = 5000;      // submissions a site keeps; they are one file
const MAX_SIZE = 20000;     // characters in one submission
const MAX_HOURLY = 500;     // submissions a site takes in an hour
const BITS = 16;            // how much work the quiet check is: about 65,000 hashes, under a second in most browsers
const LASTS = 2 * HOUR;     // how long someone has to send after the check was handed out
const PAGE = 25;

const bad = (status, error, more = {}) => ({ status, body: { error, ...more } });
// Security (kept nowhere else): what is private, or good once, is not stored by a browser or anything in between
const fresh200 = (body) => ({ status: 200, headers: { "cache-control": "private, no-store" }, body });
const isObject = (v) => !!v && typeof v === "object" && !Array.isArray(v);
const text = (v) => (typeof v === "string" || typeof v === "number" ? String(v).trim() : "");
const lower = (v) => String(v).toLowerCase();
const size = (v) => [...v].length;
const cut = (v, most) => [...v].slice(0, most).join("");
const isEditor = (user) => !!user && (user.roles || []).some((r) => ["admin", "editor"].includes(r));
/** Plain text: one kind of line break, no control characters. Markup is kept as the text it is. */
const clean = (v) => text(typeof v === "string" ? v.replace(/\r\n?/g, "\n").replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, "") : v);
/** Someone else's words on one line of a message, and not too many of them. */
const inLine = (v) => cut(v.replace(/[\u0000-\u0020\u007F\u2028\u2029]+/g, " "), 60);
const isDay = (v) => /^\d{4}-\d{2}-\d{2}$/.test(v) && !Number.isNaN(Date.parse(`${v}T00:00:00Z`)) && new Date(`${v}T00:00:00Z`).toISOString().slice(0, 10) === v;
const isoOf = (ms) => new Date(ms).toISOString();

// ---- telling people ----
/**
 * Email the addresses in the settings that something was sent (ctx.mail, spec/13 section 4b).
 * Security (private): the message says which form and page, never who sent it or what they said; that stays on the site.
 */
async function tell(ctx, form, page) {
  if (text(ctx.settings.notify) === "" || !ctx.mail) return;
  try {
    const at = page && typeof page.slug === "string" && page.slug !== "" ? await ctx.mail.link(page.slug) : "";
    const words = (key, values) => ctx.mail.text(key, values);
    const title = inLine(form.title);
    const lines = [page ? await words("onPage", { form: title, page: inLine(text(page.title) || page.id) }) : await words("noPage", { form: title })];
    if (at !== "") lines.push(at);
    lines.push("", await words("read"), await ctx.mail.link(), "", await words("answers"), "", await words("why"));
    const { reason } = await ctx.mail.send({ to: { setting: "notify" }, subject: await words("subject", { form: title }), text: lines.join("\n") });
    if (reason) ctx.log.warn(`nobody was emailed about a submission (${reason})`);
  } catch (e) {
    // it is kept by now: the person who sent it is never told it failed
    ctx.log.warn(`nobody was emailed about a submission: ${e.message}`);
  }
}

// ---- a form as it is kept ----
/** When an entry is shown, cleaned, or a message. A rule asks about a question above it, so going down once settles them all. */
function checkedRules(given, short, above, inGroup = false) {
  const g = isObject(given) ? given : {};
  const rules = [];
  const list = Array.isArray(g.rules) ? g.rules : [];
  if (list.length > MAX_RULES) return { message: `"${short}" has more than ${MAX_RULES} conditions` };
  for (const r of list) {
    if (!inGroup && isObject(r) && Array.isArray(r.rules)) {
      const { showWhen, message } = checkedRules(r, short, above, true);
      if (message) return { message };
      if (showWhen) rules.push(showWhen);
      continue;
    }
    const field = above.find((x) => x.name === text(r && r.field));
    if (!field || !TESTS[field.type]) return { message: `"${short}" has a condition on a question that is not above it` };
    const test = text(r.test);
    const asked = cut(field.label, 60);
    if (!TESTS[field.type].includes(test)) return { message: `"${short}" has a condition that does not fit "${asked}"` };
    if (["filled", "empty"].includes(test)) { rules.push({ field: field.name, test }); continue; }
    const value = typeof r.value === "boolean" ? String(r.value) : cut(clean(r.value), 200);
    if (value === "") return { message: `"${short}" has a condition on "${asked}" with no answer to compare with` };
    const fits = field.options ? field.options.includes(value) : field.type === "checkbox" ? ["true", "false"].includes(value) : TESTS[field.type].includes("above") ? NUMBER.test(value) : true;
    if (!fits) return { message: `"${short}" has a condition on an answer "${asked}" does not have` };
    rules.push({ field: field.name, test, value });
  }
  return rules.length ? { showWhen: { match: g.match === "any" ? "any" : "all", rules } } : {};
}
/** What is wrong with a formula, or "". */
function wrongFormula(formula, short, above) {
  if (formula === "") return `"${short}" needs a formula`;
  let missing = false;
  const n = reckon(formula, (name) => { const f = above.find((x) => x.name === name); if (!f || !COUNTED.includes(f.type)) missing = true; return 1; });
  if (n === undefined) return `The formula of "${short}" could not be read`;
  return missing ? `The formula of "${short}" uses a question that is not above it or is not a number` : "";
}
/** The form, cleaned, or a message saying what is wrong with it. Every writer and every shipped form goes through here. */
function checked(record) {
  const r = isObject(record) ? record : {};
  const title = clean(r.title);
  if (title === "") return { message: "A form needs a title" };
  if (size(title) > 200) return { message: "A title is at most 200 characters" };
  const from = text(r.from) || "contact";
  if (!FROM.includes(from)) return { message: "Choose who submissions are from: contact, anonymous or signed-in" };
  const given = r.fields === undefined || r.fields === null ? [] : r.fields;
  if (!Array.isArray(given) || given.length > MAX_FIELDS) return { message: `A form has at most ${MAX_FIELDS} questions` };
  let next = Number.isInteger(r.next) && r.next > 0 && r.next < 10000 ? r.next : 1;
  for (const f of given) if (isObject(f) && NAME.test(text(f.name))) next = Math.max(next, Number(text(f.name).slice(1)) + 1);
  const fields = [];
  for (const f of given) {
    const type = text(f && f.type);
    if (!TYPES.includes(type)) return { message: "Choose what kind of answer each question takes" };
    const label = clean(f.label);
    if (label === "") return { message: "Every question needs its words" };
    if (size(label) > 300) return { message: "A question is at most 300 characters" };
    const field = { name: NAME.test(text(f.name)) ? text(f.name) : `f${next++}`, type, label, help: cut(clean(f.help), 500), required: f.required === true };
    if (fields.some((x) => x.name === field.name)) return { message: "Two questions have the same name" };
    const short = cut(label, 60);
    if (["select", "radio"].includes(type)) {
      const options = [];
      const worth = [];
      const numbers = Array.isArray(f.worth) ? f.worth : [];
      for (const [i, o] of (Array.isArray(f.options) ? f.options : []).map(clean).entries()) {
        if (o === "" || options.includes(o)) continue;
        const n = text(numbers[i]);
        if (n !== "" && !NUMBER.test(n)) return { message: `"${short}" has a choice whose number is not a number` };
        options.push(o);
        worth.push(n === "" ? null : Number(n));
      }
      if (!options.length) return { message: `"${short}" needs at least one choice` };
      if (options.length > MAX_OPTIONS || options.some((o) => size(o) > 200)) return { message: `"${short}" can have ${MAX_OPTIONS} choices of 200 characters` };
      field.options = options;
      if (worth.some((n) => n !== null)) field.worth = worth;
    }
    if (type === "calculation") {
      field.formula = clean(f.formula);
      if (size(field.formula) > 500) return { message: `The formula of "${short}" is longer than 500 characters` };
      const wrong = wrongFormula(field.formula, short, fields);
      if (wrong) return { message: wrong };
      field.decimals = f.decimals === undefined || f.decimals === null || f.decimals === "" ? 2 : Number(f.decimals);
      if (!Number.isInteger(field.decimals) || field.decimals < 0 || field.decimals > 6) return { message: `"${short}" can have up to 6 decimal places` };
    }
    if (SILENT.includes(type)) field.required = false;
    const { showWhen, message } = checkedRules(f.showWhen, short, fields);
    if (message) return { message };
    if (showWhen) field.showWhen = showWhen;
    if (type === "number") {
      for (const k of ["min", "max"]) {
        const v = text(f[k]);
        if (v === "") continue;
        if (!NUMBER.test(v)) return { message: `"${short}" has a limit that is not a number` };
        field[k] = Number(v);
      }
      if (field.min !== undefined && field.max !== undefined && field.min > field.max) return { message: `"${short}" has a lowest number above its highest` };
    }
    fields.push(field);
  }
  const retired = (Array.isArray(r.retired) ? r.retired : []).filter((f) => isObject(f) && NAME.test(text(f.name)) && KEPT.includes(f.type) && !fields.some((x) => x.name === f.name)).map((f) => ({ name: f.name, type: f.type, label: cut(clean(f.label), 300) })).slice(-200);
  for (const f of retired) next = Math.max(next, Number(f.name.slice(1)) + 1);
  if (from === "anonymous" && fields.every((f) => SILENT.includes(f.type))) return { message: "Add a question first" };
  const keepDays = r.keepDays === undefined || r.keepDays === null || r.keepDays === "" ? 0 : Number(r.keepDays);
  if (!Number.isInteger(keepDays) || keepDays < 0 || keepDays > 3650) return { message: "Days to keep submissions is a whole number up to 3650, or 0 to keep them" };
  return { form: { uuid: text(r.uuid), title, description: cut(clean(r.description), 2000), fields, from, submitLabel: cut(clean(r.submitLabel), 60), confirmation: cut(clean(r.confirmation), 2000), open: r.open !== false, keepDays, next, retired } };
}
/** The form with this uuid, stored or shipped, or null. A shipped one that is not valid is as good as missing. */
async function find(ctx, id) {
  const uuid = lower(text(id));
  const record = UUID.test(uuid) ? await ctx.entities.get("form", uuid) : null;
  if (!record) return null;
  const { form, message } = checked(record);
  if (!form) { ctx.log.warn(`form ${uuid} is left out: ${message}`); return null; }
  return record.shipped ? { ...form, shipped: record.shipped } : form;
}
/** Every form there is, by title. */
async function allForms(ctx) {
  const out = [];
  for (const r of await ctx.entities.list("form")) {
    const { form } = checked(r);
    if (form) out.push(r.shipped ? { ...form, shipped: r.shipped } : form);
  }
  const key = (f) => lower(f.title);
  return out.sort((a, b) => (key(a) < key(b) ? -1 : key(a) > key(b) ? 1 : a.uuid < b.uuid ? -1 : 1));
}
const answer = (r) => (r.veto ? bad(r.veto.status || 409, r.veto.message) : r.conflict ? bad(409, "Someone else changed this form; open it again") : { form: checked(r.record).form });
/** Save what a request sent on top of what is there. A question taken off is remembered, so its answers still make sense. */
async function save(ctx, base, body) {
  const sent = isObject(body) ? body : {};
  const next = { ...base };
  delete next.shipped;
  for (const k of EDITED) if (sent[k] !== undefined) next[k] = sent[k];
  const kept = new Set((Array.isArray(next.fields) ? next.fields : []).map((f) => text(f && f.name)));
  next.retired = [...(base.retired || []), ...(base.fields || []).filter((f) => !kept.has(f.name)).map(({ name, type, label }) => ({ name, type, label }))];
  const { form, message } = checked(next);
  return form ? answer(await ctx.entities.save("form", form)) : bad(422, message);
}
const isPrivate = async (ctx) => { const site = (await ctx.entities.get("site")) || {}; const v = site.metadata && site.metadata.site && site.metadata.site.settings && site.metadata.site.settings.private; return v === true || v === "true"; };
/** The form a page may show: none on a private site to someone nobody has signed in. */
const forPage = async (ctx, id) => (!ctx.user && !ctx.visitor && (await isPrivate(ctx)) ? null : find(ctx, id));
/** The uuids a page's content embeds. */
const embedded = (content) => (String(content || "").includes("<forms-form") ? [...String(content).matchAll(/<forms-form\b[^>]*?\sform=["']?([0-9a-fA-F]{8}-[0-9a-fA-F-]{27})/g)].map((m) => lower(m[1])) : []);

// ---- what people sent ----
const listOf = (stored) => (Array.isArray(stored) ? stored.filter(isObject) : []);
/** Without what is older than its form keeps. */
function fresh(list, forms, now) {
  const days = new Map(forms.filter((f) => f.keepDays > 0).map((f) => [f.uuid, f.keepDays]));
  return days.size ? list.filter((s) => !days.has(s.form) || Date.parse(s.at) >= now - days.get(s.form) * DAY) : list;
}
const kept = async (ctx, forms) => fresh(listOf(await ctx.storage.read("submissions")), forms, ctx.now());
/** Change what is kept, as one step, and let go of what has expired on the way. */
const change = (ctx, forms, fn) => ctx.storage.update("submissions", (stored) => fn(fresh(listOf(stored), forms, ctx.now())));
const shown = (value) => (value === true ? "Yes" : value === false ? "No" : text(value));
/** The questions a form's submissions answer, those taken off last. */
const questions = (form) => [...form.fields.filter((f) => f.type !== "step"), ...form.retired].map(({ name, type, label }) => ({ name, type, label }));
/** What a submission is called in a list: who sent it, or how its first answer starts. */
function nameOf(s, form) {
  if (s.name) return s.name;
  const first = questions(form).map((q) => (["checkbox"].includes(q.type) ? "" : shown((s.values || {})[q.name]))).find((v) => v !== "");
  return first ? cut(first.replace(/\s+/g, " "), 80) : `#${String(s.id).slice(1)}`;
}
// ---- bringing in what another system kept ----
const IMPORTED = /^i[0-9a-f]{12,40}$/;
/** A moment as it is kept, or "" for anything that is not one. */
const moment = (v) => { const m = /^(\d{4}-\d{2}-\d{2})T([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(?:\.(\d{3}))?Z$/.exec(text(v)); return m && isDay(m[1]) ? `${m[1]}T${m[2]}:${m[3]}:${m[4]}.${m[5] || "000"}Z` : ""; };
/** An old answer: as its question keeps it when it can be, or else as the words it was. What somebody said is never dropped for its form. */
function oldValue(field, given) {
  if (field.type === "checkbox") return given === true || given === "true" ? true : given === false || given === "false" ? false : undefined;
  const value = clean(typeof given === "string" || typeof given === "number" ? given : "");
  if (value === "") return undefined;
  return ["number", "calculation"].includes(field.type) && NUMBER.test(value) ? Number(value) : cut(value, LONGEST[field.type] < 1000 ? 1000 : LONGEST[field.type]);
}
/** A submission from an import as it will be kept, or null. An account is never taken from a file: only the site's sign-in gives one. */
function oldSubmission(s, form) {
  const at = isObject(s) ? moment(s.at) : "";
  if (!form || at === "" || !IMPORTED.test(text(s.id))) return null;
  const given = isObject(s.values) ? s.values : {};
  const values = {};
  for (const f of questions(form)) { const v = oldValue(f, Object.hasOwn(given, f.name) ? given[f.name] : undefined); if (v !== undefined) values[f.name] = v; }
  const who = {};
  for (const [k, most] of [["name", 1000], ["email", 254]]) { const v = cut(clean(s[k]).replace(/\n/g, " "), most); if (v !== "") who[k] = v; }
  return Object.keys(values).length || Object.keys(who).length ? { id: text(s.id), form: form.uuid, at, page: "", pageTitle: cut(clean(s.pageTitle).replace(/\n/g, " "), 200), ...who, values } : null;
}
const newest = (list) => list.map((s, at) => ({ s, at })).sort((a, b) => (a.s.at < b.s.at ? 1 : a.s.at > b.s.at ? -1 : b.at - a.at)).map((x) => x.s);

/** One answer: its value, or what is wrong with it as a word the block has a sentence for. */
function valueOf(field, given) {
  if (field.type === "checkbox") {
    const on = given === true || given === "true";
    return field.required && !on ? { problem: "required" } : { value: on };
  }
  if (given !== undefined && given !== null && typeof given !== "string" && typeof given !== "number") return { problem: "invalid" };
  const value = clean(given);
  if (value === "") return field.required ? { problem: "required" } : {};
  if (size(value) > LONGEST[field.type]) return { problem: "long" };
  if (field.type === "email") return EMAIL.test(value) ? { value } : { problem: "email" };
  if (field.type === "date") return isDay(value) ? { value } : { problem: "date" };
  if (field.type === "number") {
    if (!NUMBER.test(value)) return { problem: "number" };
    const n = Number(value);
    return (field.min !== undefined && n < field.min) || (field.max !== undefined && n > field.max) ? { problem: "range" } : { value: n };
  }
  if (field.options) return field.options.includes(value) ? { value } : { problem: "invalid" };
  return { value };
}

// ---- the quiet check ----
// Security (quiet check): a submission carries proof of a little work done in the browser. The server hands out a signed
// value tied to one form; it expires, and it is good for one submission. Nothing about the browser is in it.
const signed = (key, form, expires, nonce) => createHmac("sha256", key).update(`${form}|${expires}|${nonce}`).digest("hex");
/** The key it is signed with, made the first time it is needed. */
async function keyOf(ctx) {
  const stored = await ctx.storage.read("guard");
  if (isObject(stored) && text(stored.key) !== "") return stored.key;
  let key = "";
  await ctx.storage.update("guard", (now) => {
    const g = isObject(now) ? now : {};
    key = text(g.key) || randomBytes(32).toString("hex");
    return { ...g, key };
  });
  return key;
}
/** The nonce of a check that is ours, still good and worked out; "" for any other. */
function proven(check, key, form, now) {
  const m = CHECK.exec(typeof check === "string" ? check : "");
  if (!m || Number(m[1]) <= now || Number(m[1]) > now + LASTS) return "";
  if (!timingSafeEqual(Buffer.from(m[3]), Buffer.from(signed(key, form, m[1], m[2])))) return "";
  return createHash("sha256").update(check).digest().readUInt32BE(0) >>> (32 - BITS) === 0 ? m[2] : "";
}
/** Take a number for a submission, once per check and no more than the hour allows. */
async function take(ctx, nonce, expires) {
  const now = ctx.now();
  let took = { full: true };
  await ctx.storage.update("guard", (stored) => {
    const g = isObject(stored) ? { ...stored } : {};
    const used = Object.fromEntries(Object.entries(isObject(g.used) ? g.used : {}).filter(([, until]) => until > now));
    if (used[nonce]) { took = { again: true }; return g; }
    if (!Number.isInteger(g.since) || now - g.since >= HOUR) { g.since = now; g.count = 0; }
    if (g.count >= MAX_HOURLY) return g;
    g.count += 1;
    g.seq = (Number.isInteger(g.seq) ? g.seq : 0) + 1;
    used[nonce] = expires;
    took = { id: `s${g.seq}` };
    return { ...g, used };
  });
  return took;
}
/** The host part of an Origin header or of the site's address. */
const hostOf = (url) => { const m = /^[a-z][a-z0-9+.-]*:\/\/([^/?#]*)/i.exec(String(url)); return m ? lower(m[1]) : ""; };
const AGAIN = "This form was open for a while. Please send it again.";

/** One row of a spreadsheet. A cell that starts like a formula is kept from being one. */
const row = (cells) => `${cells.map((c) => { let v = shown(c); if (/^[=+\-@\t]/.test(v) && !NUMBER.test(v)) v = `'${v}`; return /[",\n]/.test(v) ? `"${v.replace(/"/g, '""')}"` : v; }).join(",")}\r\n`;
const guard = (ctx) => { const { form, message } = checked(ctx.subject); return form ? { ...ctx.subject, ...form } : ctx.veto(message, 422); };
const notYours = bad(403, "Only site editors can read submissions");

export default {
  operations: {
    /**
     * Implements operation formsList.
     *
     * Every form by title, the site's own and those plugins ship, with how many submissions each has.
     *
     * @param {object} ctx
     * @returns {Promise<object>}  { forms, kept, most, knowsVisitors }
     */
    async formsList(ctx) {
      const forms = await allForms(ctx);
      const list = isEditor(ctx.user) ? await kept(ctx, forms) : [];
      const counts = new Map();
      for (const s of list) counts.set(s.form, (counts.get(s.form) || 0) + 1);
      return { forms: forms.map((f) => ({ ...f, submissions: counts.get(f.uuid) || 0 })), kept: list.length, most: MAX_KEPT, knowsVisitors: ctx.site.knowsVisitors === true };
    },
    /**
     * Implements operation formsGet.
     *
     * One form, and the pages that show it, so someone about to change or delete it knows where it is used.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id
     * @returns {Promise<object>}  { form, pages: [{ id, title }] }, or a 404
     */
    async formsGet(ctx, req) {
      const form = await find(ctx, req.params.id);
      if (!form) return bad(404, "No such form");
      const pages = (await ctx.entities.list("page")).filter((p) => embedded(p.content).includes(form.uuid)).map((p) => ({ id: p.id, title: text(p.title) || p.id }));
      return { form, pages };
    },
    /**
     * Implements operation formsCreate.
     *
     * Saves a new form after checking it.
     *
     * @param {object} ctx
     * @param {object} req  req.body: the form
     * @returns {Promise<object>}  { form }, or a 422 saying what is wrong
     */
    async formsCreate(ctx, req) {
      if ((await ctx.entities.list("form")).length >= MAX_FORMS) return bad(422, `A site keeps at most ${MAX_FORMS} forms`);
      return save(ctx, { uuid: randomUUID() }, req.body);
    },
    /**
     * Implements operation formsImport.
     *
     * Brings in forms and what people sent with them from a file another system's were written to (`hax port records --to forms`). What is here already stays as it is, so a file can be sent twice. Nobody is emailed and no hook runs for an old submission.
     *
     * @param {object} ctx
     * @param {object} req  req.body: { plugin: "forms", records: { form: [], submission: [] } }
     * @returns {Promise<object>}  { forms, submissions: each { added, there }, noRoom, refused: [{ title, error }] }, or a 403 or 422
     */
    async formsImport(ctx, req) {
      if (!isEditor(ctx.user)) return notYours;
      const b = isObject(req.body) ? req.body : {};
      const given = isObject(b.records) ? b.records : {};
      const sent = { form: Array.isArray(given.form) ? given.form : [], submission: Array.isArray(given.submission) ? given.submission : [] };
      if (b.plugin !== "forms" || (!sent.form.length && !sent.submission.length)) return bad(422, "That is not a file of forms");
      const count = { forms: { added: 0, there: 0 }, submissions: { added: 0, there: 0 } };
      const refused = [];
      const have = new Map((await allForms(ctx)).map((f) => [f.uuid, f]));
      let room = MAX_FORMS - (await ctx.entities.list("form")).length;
      for (const r of sent.form) {
        const uuid = isObject(r) ? lower(text(r.uuid)) : "";
        if (have.has(uuid)) { count.forms.there += 1; continue; }
        const { form, message } = UUID.test(uuid) ? checked({ ...Object.fromEntries(EDITED.map((k) => [k, r[k]])), uuid }) : { message: "It has no id" };
        const wrong = message || (room < 1 ? `A site keeps at most ${MAX_FORMS} forms` : "");
        const r2 = wrong ? null : answer(await ctx.entities.save("form", form));
        if (!r2 || !r2.form) { refused.push({ title: cut(clean(isObject(r) ? r.title : ""), 200), error: wrong || r2.body.error }); continue; }
        have.set(uuid, r2.form);
        room -= 1;
        count.forms.added += 1;
      }
      const old = sent.submission.map((s) => oldSubmission(s, isObject(s) ? have.get(lower(text(s.form))) : null));
      const unread = old.filter((s) => !s).length;
      if (unread) refused.push({ title: "", error: `${unread} submissions could not be read or are for a form that is not here` });
      const forms = [...have.values()];
      let noRoom = 0;
      await change(ctx, forms, (list) => {
        const ids = new Set(list.map((s) => s.id));
        const next = [...list];
        noRoom = 0;
        count.submissions = { added: 0, there: 0 };
        // older than its form keeps them: it would be gone by the morning
        for (const s of fresh(old.filter(Boolean), forms, ctx.now())) {
          if (ids.has(s.id)) { count.submissions.there += 1; continue; }
          if (next.length >= MAX_KEPT) { noRoom += 1; continue; }
          ids.add(s.id);
          next.push(s);
          count.submissions.added += 1;
        }
        return next;
      });
      return fresh200({ ...count, noRoom, refused: refused.slice(0, 50) });
    },
    /**
     * Implements operation formsUpdate.
     *
     * Changes one of the site's own forms; every page that shows it follows. A shipped form is refused.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.body: what changes
     * @returns {Promise<object>}  { form }, a 404, a 409 for a shipped form or a 422
     */
    async formsUpdate(ctx, req) {
      const form = await find(ctx, req.params.id);
      if (!form) return bad(404, "No such form");
      if (form.shipped) return bad(409, `This form comes with ${form.shipped.title} and is read-only; make a copy to change it`);
      return save(ctx, form, req.body);
    },
    /**
     * Implements operation formsDelete.
     *
     * Deletes one of the site's own forms and everything people sent with it.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id
     * @returns {Promise<object>}  { deleted }, a 404 or a 409 for a shipped form
     */
    async formsDelete(ctx, req) {
      const form = await find(ctx, req.params.id);
      if (!form) return bad(404, "No such form");
      if (form.shipped) return bad(409, `This form comes with ${form.shipped.title} and is read-only`);
      const r = await ctx.entities.delete("form", form.uuid);
      return r && r.veto ? bad(r.veto.status || 409, r.veto.message) : { deleted: form.uuid };
    },
    /**
     * Implements operation formsCopy.
     *
     * Saves a form's questions and settings under a new uuid as the site's own, which is how a shipped form is changed. Submissions stay with the original.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.body.title: its name, else the original's with (copy)
     * @returns {Promise<object>}  { form }, or a 404
     */
    async formsCopy(ctx, req) {
      const from = await find(ctx, req.params.id);
      if (!from) return bad(404, "No such form");
      return save(ctx, { ...from, uuid: randomUUID(), retired: [], next: 1, title: text(req.body && req.body.title) || `${cut(from.title, 190)} (copy)` }, {});
    },
    /**
     * Implements operation formsShow.
     *
     * What a page needs to draw a form. A private site answers only someone signed in; a form that is not there is a 404 that names no plugin. A form from the person signed in tells them the name it will keep, or that they have to sign in.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id
     * @returns {Promise<object>}  { form }, or a 404
     */
    async formsShow(ctx, req) {
      const form = await forPage(ctx, req.params.id);
      if (!form) return bad(404, "Nothing to show");
      const { uuid, title, description, fields, from, submitLabel, confirmation, open } = form;
      const signIn = from === "signed-in" && !ctx.visitor;
      return { form: { uuid, title, description, fields: open && !signIn ? fields : [], from, submitLabel, confirmation, open, ...(from !== "signed-in" ? {} : signIn ? { signIn } : { sentAs: ctx.visitor.displayName }) } };
    },
    /**
     * Implements operation formsCheck.
     *
     * Hands out the quiet check for one submission of a form: a signed value the browser finds a number for.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id
     * @returns {Promise<object>}  { check, bits, lasts }, or a 404
     */
    async formsCheck(ctx, req) {
      const form = await forPage(ctx, req.params.id);
      if (!form || !form.open) return bad(404, "Nothing to show");
      const expires = ctx.now() + LASTS;
      const nonce = randomBytes(16).toString("hex");
      return fresh200({ check: `${expires}.${nonce}.${signed(await keyOf(ctx), form.uuid, expires, nonce)}`, bits: BITS, lasts: LASTS });
    },
    /**
     * Implements operation formsSubmit.
     *
     * Takes what someone filled in: from this site only, held to the form's questions, with the quiet check done and the field people don't see left empty. What is wrong is said for each question, and nothing is kept then.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.body: { values, name, email, page, check, website }; req.headers.origin
     * @returns {Promise<object>}  { received }, or a 403, 404, 409 (send it again), 422 with problems, 429 or 503
     */
    async formsSubmit(ctx, req) {
      const b = isObject(req.body) ? req.body : {};
      const headers = req.headers || {};
      // Security (origin): another site can't post here from someone's browser
      const origin = hostOf(headers.origin || "");
      if (text(headers.origin) !== "" && origin !== hostOf(ctx.site.url) && origin !== lower(headers.host || "")) return bad(403, "Cross-origin request denied");
      const form = await forPage(ctx, req.params.id);
      if (!form) return bad(404, "This form is no longer here");
      if (!form.open) return bad(409, "This form is closed");
      // Security (signed in): the name comes from the site's sign-in, never from what was sent
      if (form.from === "signed-in" && !ctx.visitor) return bad(401, "unauthorized", { code: "SIGN_IN_REQUIRED" });
      // said out loud: a person whose browser filled it in must not think it was sent
      if (text(b.website) !== "") return bad(422, "This could not be sent. Reload the page and try again.");
      const given = isObject(b.values) ? b.values : {};
      const problems = {};
      const contact = form.from === "signed-in" ? { name: ctx.visitor.displayName, account: ctx.visitor.id } : {};
      if (form.from === "contact") {
        for (const f of [{ name: "name", type: "text", required: true }, { name: "email", type: "email", required: true }]) {
          const { value, problem } = valueOf(f, b[f.name]);
          if (problem) problems[f.name] = problem;
          else contact[f.name] = value.replace(/\n/g, " ");
        }
      }
      let total = 0;
      // Security (only what was asked): an answer to a question that was not shown is dropped, and a calculation is worked
      // out here, whatever the browser sent for it
      const { values } = walk(form.fields, (f) => {
        const { value, problem } = valueOf(f, Object.hasOwn(given, f.name) ? given[f.name] : undefined);
        if (problem) problems[f.name] = problem;
        else if (value !== undefined) total += size(String(value));
        return problem ? undefined : value;
      });
      if (Object.keys(problems).length) return bad(422, "Some answers need another look", { problems });
      if (total > MAX_SIZE) return bad(422, "That is more than a form can take. Shorten your answers and try again.");
      const nonce = proven(b.check, await keyOf(ctx), form.uuid, ctx.now());
      if (nonce === "") return bad(409, AGAIN, { again: true });
      const forms = await allForms(ctx);
      const full = bad(503, "This form can't take any more right now. Please try again later.");
      if ((await kept(ctx, forms)).length >= MAX_KEPT) return full;
      const page = typeof b.page === "string" && b.page.length <= 200 ? await ctx.entities.get("page", b.page) : null;
      const subject = { form: { uuid: form.uuid, title: form.title }, page: page ? { id: page.id, title: text(page.title) || page.id } : null, name: contact.name || "", email: contact.email || "", account: contact.account || "", answers: form.fields.filter((f) => values[f.name] !== undefined).map((f) => ({ name: f.name, label: f.label, type: f.type, value: values[f.name] })) };
      const before = await ctx.hooks.fire("forms.before.submit", structuredClone(subject));
      if (before.veto) return bad(before.veto.status || 422, before.veto.message);
      const took = await take(ctx, nonce, Number(b.check.split(".")[0]));
      if (took.again) return bad(409, AGAIN, { again: true });
      if (took.full) return bad(429, "This form is very busy. Please try again later.");
      const item = { id: took.id, form: form.uuid, at: isoOf(ctx.now()), page: subject.page ? subject.page.id : "", pageTitle: subject.page ? subject.page.title : "", ...contact, values };
      let stored = false;
      await change(ctx, forms, (list) => { stored = list.length < MAX_KEPT; return stored ? [...list, item] : list; });
      if (!stored) return full;
      await ctx.hooks.fire("forms.after.submit", { id: item.id, at: item.at, ...subject });
      await tell(ctx, form, page);
      return { received: true };
    },
    /**
     * Implements operation formsSubmissions.
     *
     * What people sent with one form, newest first, a page at a time, with the questions they answered.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.query.q: words to look for; req.query.page
     * @returns {Promise<object>}  { form, questions, items, total, page, pageSize }, or a 403 or 404
     */
    async formsSubmissions(ctx, req) {
      if (!isEditor(ctx.user)) return notYours;
      const form = await find(ctx, req.params.id);
      if (!form) return bad(404, "No such form");
      const q = isObject(req.query) ? req.query : {};
      const words = cut(lower(text(q.q)), 200).split(/\s+/).filter(Boolean);
      const page = /^[1-9]\d{0,5}$/.test(text(q.page)) ? Number(text(q.page)) : 1;
      const asked = questions(form);
      const found = newest((await kept(ctx, await allForms(ctx))).filter((s) => {
        if (s.form !== form.uuid) return false;
        const hay = lower([s.name, s.email, s.account, s.pageTitle, ...asked.map((f) => shown((s.values || {})[f.name]))].map(text).join(" "));
        return words.every((w) => hay.includes(w));
      }));
      return fresh200({ form: { uuid: form.uuid, title: form.title, from: form.from }, questions: asked, items: found.slice((page - 1) * PAGE, page * PAGE), total: found.length, page, pageSize: PAGE });
    },
    /**
     * Implements operation formsSubmissionsDelete.
     *
     * Deletes submissions for good: the ones named, or with email or account everything that person sent with any form.
     *
     * @param {object} ctx
     * @param {object} req  req.body: { ids } or { email }
     * @returns {Promise<object>}  { deleted: how many }, or a 403 or 422
     */
    async formsSubmissionsDelete(ctx, req) {
      if (!isEditor(ctx.user)) return notYours;
      const b = isObject(req.body) ? req.body : {};
      const ids = new Set((Array.isArray(b.ids) ? b.ids : []).map(text));
      const email = lower(text(b.email));
      const account = text(b.account);
      if (!ids.size && email === "" && account === "") return bad(422, "Say which submissions to delete");
      const forms = await allForms(ctx);
      const addresses = new Map(forms.map((f) => [f.uuid, questions(f).filter((q) => q.type === "email").map((q) => q.name)]));
      const theirs = (s) => (account !== "" && s.account === account) || email !== "" && [s.email, ...(addresses.get(s.form) || []).map((n) => (s.values || {})[n])].some((v) => lower(text(v)) === email);
      let deleted = 0;
      await change(ctx, forms, (list) => {
        const left = list.filter((s) => !ids.has(s.id) && !theirs(s));
        deleted = list.length - left.length;
        return left;
      });
      return { deleted };
    },
    /**
     * Implements operation formsExport.
     *
     * Everything sent with one form, oldest first, as a spreadsheet (CSV) or as JSON.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.query.format: csv or json
     * @returns {Promise<object>}  { name, type, content }, or a 403 or 404
     */
    async formsExport(ctx, req) {
      if (!isEditor(ctx.user)) return notYours;
      const form = await find(ctx, req.params.id);
      if (!form) return bad(404, "No such form");
      const asked = questions(form);
      const items = newest((await kept(ctx, await allForms(ctx))).filter((s) => s.form === form.uuid)).reverse();
      const file = lower(form.title).replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "") || "form";
      if (text(req.query && req.query.format) === "json") {
        const all = items.map((s) => ({ id: s.id, sent: s.at, page: s.pageTitle || "", ...(form.from === "contact" || s.email ? { name: s.name || "", email: s.email || "" } : {}), ...(s.account ? { name: s.name || "", account: s.account } : {}), answers: asked.filter((f) => (s.values || {})[f.name] !== undefined).map((f) => ({ question: f.label, answer: s.values[f.name] })) }));
        return fresh200({ name: `${file}.json`, type: "application/json", content: `${JSON.stringify({ form: form.title, submissions: all })}\n` });
      }
      const mail = form.from === "contact" || items.some((s) => s.email);
      const accounts = form.from === "signed-in" || items.some((s) => s.account);
      const heads = [...(mail || accounts ? ["Name"] : []), ...(mail ? ["Email"] : []), ...(accounts ? ["Account"] : [])];
      const whose = (s) => [...(mail || accounts ? [s.name || ""] : []), ...(mail ? [s.email || ""] : []), ...(accounts ? [s.account || ""] : [])];
      return fresh200({ name: `${file}.csv`, type: "text/csv", content: row(["Sent", "Page", ...heads, ...asked.map((f) => f.label)]) + items.map((s) => row([s.at, s.pageTitle || "", ...whose(s), ...asked.map((f) => (s.values || {})[f.name])])).join("") });
    },
  },
  contracts: {
    "views.source": {
      /**
       * Implements contract views.source, operation describe.
       *
       * Offers every submission as one private source, and each form's as one of its own with its questions as fields.
       *
       * @param {object} ctx
       * @returns {Promise<object>}  { title, sources }
       */
      describe: async (ctx) => {
        const start = [{ name: "title", title: "From", type: "text" }];
        const end = [{ name: "created", title: "Sent", type: "date" }, { name: "page", title: "Page", type: "text" }];
        const types = { number: "number", calculation: "number", date: "date" };
        return {
          title: "Forms",
          sources: [
            { id: "submissions", title: "Form submissions", private: true, fields: [...start, { name: "form", title: "Form", type: "text" }, ...end, { name: "email", title: "Email", type: "text" }, { name: "account", title: "Account", type: "text" }] },
            ...(await allForms(ctx)).map((f) => ({ id: `f-${f.uuid}`, title: `Form: ${cut(f.title, 100)}`, private: true, fields: [...start, ...end, ...(f.from === "contact" ? [{ name: "email", title: "Email", type: "text" }] : []), ...(f.from === "signed-in" ? [{ name: "account", title: "Account", type: "text" }] : []), ...questions(f).map((q) => ({ name: q.name, title: cut(q.label, 80), type: types[q.type] || "text" }))] })),
          ],
        };
      },
      /**
       * Implements contract views.source, operation records.
       *
       * What people sent, newest first. Views shows it only to people who can edit the site.
       *
       * @param {object} ctx
       * @param {object} input  { source }
       * @returns {Promise<object>}  { records }
       */
      records: async (ctx, input) => {
        const source = text(input && input.source);
        const forms = await allForms(ctx);
        const byId = new Map(forms.map((f) => [f.uuid, f]));
        const list = newest(await kept(ctx, forms)).filter((s) => byId.has(s.form) && (source === "submissions" || source === `f-${s.form}`));
        return { records: list.map((s) => {
          const form = byId.get(s.form);
          return { id: s.id, title: nameOf(s, form), form: form.title, created: s.at, page: s.pageTitle || "", email: s.email || "", account: s.account || "", ...Object.fromEntries(questions(form).map((q) => [q.name, ["number", "calculation"].includes(q.type) ? (s.values || {})[q.name] : shown((s.values || {})[q.name])])) };
        }) };
      },
    },
  },
  /**
   * Implements schedule prune.
   *
   * Deletes submissions older than their form keeps them.
   *
   * @param {object} ctx
   * @returns {Promise<void>}
   */
  async prune(ctx) {
    await change(ctx, await allForms(ctx), (list) => list);
  },
  hooks: {
    /**
     * Implements hook entity.before.create.
     *
     * Holds every new form to the same rules, whoever writes it.
     *
     * @param {object} ctx  ctx.subject: the form
     * @returns {Promise<object>}  the form, cleaned
     */
    "entity.before.create": async (ctx) => guard(ctx),
    /**
     * Implements hook entity.before.update.
     *
     * Holds a changed form to the same rules as a new one.
     *
     * @param {object} ctx  ctx.subject: the form
     * @returns {Promise<object>}  the form, cleaned
     */
    "entity.before.update": async (ctx) => guard(ctx),
    /**
     * Implements hook entity.after.delete.
     *
     * Deletes what people sent with the form.
     *
     * @param {object} ctx  ctx.subject: the form
     * @returns {Promise<void>}
     */
    "entity.after.delete": async (ctx) => { await ctx.storage.update("submissions", (stored) => listOf(stored).filter((s) => s.form !== ctx.subject.uuid)); },
  },
};
