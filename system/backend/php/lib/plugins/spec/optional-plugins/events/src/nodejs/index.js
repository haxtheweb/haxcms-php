// Events (Node). Mirrored in src/php/Plugin.php; both must write identical bytes.
import { createHash, randomBytes } from "node:crypto";
import { MAX_BYTES, MAX_ROWS, alike, clean, columnsOf, csvRows, datesIn, fromCsv, fromIcs, look, plain, typo } from "./import.js";

const DAY = 86400000;
const order = (a, b) => (a < b ? -1 : a > b ? 1 : 0);
const STATUSES = ["scheduled", "tentative", "cancelled", "postponed"];
const MAX_NODES = 50;
const KEEP_PAST_DAYS = 365;
// how far ahead a repeating event is written out in the files; every change and rebuild moves it on
const AHEAD_DAYS = 730;
const MAX_DATES = 2000;
const text = (v) => (typeof v === "string" || typeof v === "number" ? String(v).trim() : "");
const bad = (status, error) => ({ status, body: { error } });

// ---- times: said in a zone ("2027-01-15 18:00"), kept as UTC ISO date-times; an all-day event keeps plain dates ----
const wall = (ms, zone) => {
  const p = Object.fromEntries(new Intl.DateTimeFormat("en-CA", { timeZone: zone, hourCycle: "h23", year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit" }).formatToParts(new Date(ms)).map((x) => [x.type, x.value]));
  return `${p.year}-${p.month}-${p.day} ${p.hour}:${p.minute}`;
};
// named zones only: PHP also knows offsets and abbreviations, which name no place's clock changes
const known = (zone) => {
  if (!/^(UTC|[A-Za-z_]+(\/[A-Za-z0-9_+-]+)+)$/.test(zone)) return false;
  try { wall(0, zone); return true; } catch { return false; }
};
const isDate = (s) => /^\d{4}-\d{2}-\d{2}$/.test(s) && !Number.isNaN(Date.parse(`${s}T00:00:00Z`)) && new Date(`${s}T00:00:00Z`).toISOString().startsWith(s);
/** What was written for a time: null for nothing, undefined for something that is no time, a date, or a UTC date-time. */
function when(value, zone) {
  const s = text(value);
  if (s === "") return null;
  if (isDate(s)) return s;
  const m = /^(\d{4}-\d{2}-\d{2})[ T](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})?$/.exec(s);
  if (!m || !isDate(m[1]) || +m[2] > 23 || +m[3] > 59 || +(m[4] || 0) > 59) return undefined;
  const utc = Date.parse(`${m[1]}T${m[2]}:${m[3]}:${m[4] || "00"}Z`);
  let at = utc;
  if (m[5] && m[5] !== "Z") at = utc - (m[5][0] === "-" ? -1 : 1) * (+m[5].slice(1, 3) * 60 + +m[5].slice(4)) * 60000;
  // the zone's offset at that moment: twice, because the first guess may fall on the other side of a clock change
  else if (!m[5]) for (let i = 0; i < 2; i++) at = utc - (Date.parse(`${wall(at - (at % 60000), zone).replace(" ", "T")}:00Z`) - (at - (at % 60000)));
  return new Date(at).toISOString();
}
const nextDay = (date) => new Date(Date.parse(`${date}T00:00:00Z`) + DAY).toISOString().slice(0, 10);
const startMs = (e) => Date.parse(isDate(e.start) ? when(`${e.start} 00:00`, e.timeZone) : e.start);
/** When it is over: its end, the end of its last day, or its start when no end is known. */
const endMs = (e) => (isDate(e.start) ? Date.parse(when(`${nextDay(e.end || e.start)} 00:00`, e.timeZone)) : Date.parse(e.end || e.start));
const said = (t, zone) => (!t ? "" : isDate(t) ? t : wall(Date.parse(t), zone));

// ---- repeating events: kept as an iCalendar rule (RFC 5545), counted in the days of the event's own zone ----
const WEEK = ["MO", "TU", "WE", "TH", "FR", "SA", "SU"];
const SHORT = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];
const LONG = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"];
const LAST_DAY = 2932896; // 9999-12-31
const dayNo = (date) => Date.parse(`${date}T00:00:00Z`) / DAY;
const dateOf = (n) => new Date(n * DAY).toISOString().slice(0, 10);
const weekday = (n) => (((n + 3) % 7) + 7) % 7; // 0 is Monday
const monthNo = (date) => Number(date.slice(0, 4)) * 12 + Number(date.slice(5, 7)) - 1;
const monthStart = (m) => dayNo(`${String(Math.floor(m / 12)).padStart(4, "0")}-${String((m % 12) + 1).padStart(2, "0")}-01`);
/** Which one of its weekday in the month a day is: 1 to 5. */
const nth = (date) => Math.ceil(Number(date.slice(8)) / 7);
/** A kept rule ("FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE;UNTIL=20270501") in parts. */
function parts(rule) {
  const p = Object.fromEntries(rule.split(";").map((x) => x.split("=")));
  const until = p.UNTIL || "";
  return { freq: p.FREQ, every: Number(p.INTERVAL || 1), byday: p.BYDAY ? p.BYDAY.split(",") : [], until: until ? `${until.slice(0, 4)}-${until.slice(4, 6)}-${until.slice(6, 8)}` : "" };
}
/** The days (as day numbers) a rule names from one day to another, first being the event's own first day. */
function daysOf(rule, first, from, to, max = MAX_DATES) {
  const r = parts(rule);
  const start = dayNo(first);
  const low = Math.max(start, from);
  const high = Math.min(to, r.until ? dayNo(r.until) : LAST_DAY, LAST_DAY);
  const out = [];
  const add = (n) => { if (n >= low && n <= high && out.length < max) out.push(n); };
  if (r.freq === "DAILY") {
    for (let n = start + Math.ceil((low - start) / r.every) * r.every; n <= high && out.length < max; n += r.every) add(n);
  } else if (r.freq === "WEEKLY") {
    const days = r.byday.length ? r.byday.map((d) => WEEK.indexOf(d)) : [weekday(start)];
    const step = 7 * r.every;
    const monday = start - weekday(start);
    for (let n = monday + Math.floor((low - monday) / step) * step; n <= high && out.length < max; n += step) for (const d of days) add(n + d);
  } else {
    const step = r.freq === "YEARLY" ? 12 * r.every : r.every;
    const month = monthNo(first);
    const which = r.byday.length ? /^(-?\d)([A-Z]{2})$/.exec(r.byday[0]) : null;
    for (let m = month + Math.max(0, Math.floor((monthNo(dateOf(low)) - month) / step)) * step; m < 120000 && monthStart(m) <= high && out.length < max; m += step) {
      const one = monthStart(m);
      const next = m + 1 < 120000 ? monthStart(m + 1) : LAST_DAY + 1;
      let n;
      if (which && which[1] === "-1") n = next - 1 - ((weekday(next - 1) - WEEK.indexOf(which[2]) + 7) % 7);
      else if (which) n = one + ((WEEK.indexOf(which[2]) - weekday(one) + 7) % 7) + (Number(which[1]) - 1) * 7;
      else n = one + Number(first.slice(8)) - 1;
      // a month without that day (the 31st, a fifth Friday) is passed over
      if (n < next) add(n);
    }
  }
  return out;
}
/** A rule as it is kept, or a message. A rule here always names the event's own first day, so the two can't disagree. */
function ruleOf(value, start, zone) {
  const s = text(value).replace(/[a-z]/g, (c) => c.toUpperCase()).replace(/^RRULE:/, "");
  if (s === "") return { rule: "" };
  const p = {};
  for (const x of s.split(";").filter(Boolean)) {
    const at = x.indexOf("=");
    if (at < 1 || p[x.slice(0, at)] !== undefined) return { message: "Write how it repeats like FREQ=WEEKLY;BYDAY=MO,WE;UNTIL=20270501" };
    p[x.slice(0, at)] = x.slice(at + 1);
  }
  const first = said(start, zone).slice(0, 10);
  const day = weekday(dayNo(first));
  if (!["DAILY", "WEEKLY", "MONTHLY", "YEARLY"].includes(p.FREQ)) return { message: "An event repeats DAILY, WEEKLY, MONTHLY or YEARLY" };
  if (p.INTERVAL !== undefined && !/^0*[1-9]\d?$/.test(p.INTERVAL)) return { message: "An event repeats every 1 to 99 days, weeks, months or years" };
  const every = Number(p.INTERVAL || 1);
  let byday = p.BYDAY ? p.BYDAY.split(",") : [];
  if (p.FREQ === "WEEKLY") {
    if (byday.some((d) => !WEEK.includes(d))) return { message: "Days are MO, TU, WE, TH, FR, SA and SU" };
    byday = WEEK.filter((d) => byday.includes(d));
    if (byday.length && !byday.includes(WEEK[day])) return { message: `The first date is a ${LONG[day]}: add ${SHORT[day]} to its days, or start on one of them` };
    // its own weekday only: the rule then follows the event when it moves to another day
    if (byday.length === 1) byday = [];
  } else if (p.FREQ === "MONTHLY" && byday.length) {
    const m = byday.length === 1 ? /^\+?(-1|[1-5])([A-Z]{2})$/.exec(byday[0]) : null;
    if (!m || !WEEK.includes(m[2])) return { message: "A monthly event has one weekday, such as 2TU for the second Tuesday or -1FR for the last Friday" };
    byday = [m[1] + m[2]];
    if (m[2] !== WEEK[day] || (m[1] === "-1" ? dayNo(first) + 7 < monthStart(monthNo(first) + 1) : Number(m[1]) !== nth(first))) return { message: `The first date, ${first}, is not one of the days it repeats on` };
  } else if (byday.length) return { message: "Days go with an event that repeats weekly or monthly" };
  // what only says again what the first date says is let go; anything else would be lost, so it is refused
  const number = (k) => (/^\d{1,2}$/.test(p[k] || "") ? Number(p[k]) : -1);
  const sameAsFirst = { BYMONTHDAY: ["MONTHLY", "YEARLY"].includes(p.FREQ) && !byday.length && number("BYMONTHDAY") === Number(first.slice(8)), BYMONTH: p.FREQ === "YEARLY" && number("BYMONTH") === Number(first.slice(5, 7)), WKST: p.WKST === "MO" || p.FREQ !== "WEEKLY" || every === 1 || !byday.length };
  const other = Object.keys(p).find((k) => !["FREQ", "INTERVAL", "BYDAY", "UNTIL", "COUNT"].includes(k) && !sameAsFirst[k]);
  if (other !== undefined) return { message: `An event can't repeat by ${other.slice(0, 20)} here` };
  let until = "";
  const rule = () => `FREQ=${p.FREQ}${every > 1 ? `;INTERVAL=${every}` : ""}${byday.length ? `;BYDAY=${byday.join(",")}` : ""}${until ? `;UNTIL=${until.replace(/-/g, "")}` : ""}`;
  if (p.UNTIL !== undefined && p.COUNT !== undefined) return { message: "Give a last date or a number of times, not both" };
  if (p.UNTIL !== undefined) {
    const m = /^(\d{4})-?(\d{2})-?(\d{2})(?:T(\d{2}):?(\d{2}):?(\d{2})(Z?))?$/.exec(p.UNTIL);
    const last = m ? when(`${m[1]}-${m[2]}-${m[3]}${m[4] ? ` ${m[4]}:${m[5]}:${m[6]}${m[7]}` : ""}`, zone) : undefined;
    if (!last) return { message: "Write the last date like 2027-05-01" };
    until = said(last, zone).slice(0, 10);
    // a last moment earlier in the day than the event: the day before is the last one
    if (!isDate(last) && !isDate(start) && when(`${until} ${said(start, zone).slice(11)}`, zone) > last) until = dateOf(dayNo(until) - 1);
    if (until < first) return { message: "The last date is before the first" };
  }
  if (p.COUNT !== undefined) {
    if (!/^0*[1-9]\d{0,2}$/.test(p.COUNT)) return { message: "A number of times is 1 to 999" };
    // kept as the last date, so there is one way to say when it ends
    until = dateOf(daysOf(rule(), first, 0, LAST_DAY, Number(p.COUNT)).pop());
  }
  return { rule: rule() };
}
/** Dates written one after another, in order, once each; null when one of them is no date. */
function datesOf(value) {
  const all = text(value).split(/[ \t\r\n,;]+/).filter(Boolean);
  return all.every(isDate) && all.length <= 500 ? [...new Set(all)].sort(order) : null;
}
/** Each time an event happens between two moments, as the event with that time. An event that does not repeat is itself. */
function times(e, from, to) {
  if (!e.repeats) return [e];
  const start = said(e.start, e.timeZone);
  const end = said(e.end, e.timeZone);
  const first = dayNo(start.slice(0, 10));
  const long = end ? dayNo(end.slice(0, 10)) - first : 0;
  const day = (ms) => Math.floor(ms / DAY);
  const skip = datesOf(e.skip) || [];
  const off = datesOf(e.cancelledOn) || [];
  const at = (n, written) => { const d = dateOf(Math.min(n, LAST_DAY)); return written.length > 10 ? when(`${d} ${written.slice(11)}`, e.timeZone) : d; };
  // a day wider on each side: a zone's day is not UTC's
  return daysOf(e.repeats, start.slice(0, 10), day(from) - long - 2, day(to) + 1)
    .map((n) => ({ n, date: dateOf(n) }))
    .filter((x) => !skip.includes(x.date))
    .map(({ n, date }) => {
      const s = n === first ? e.start : at(n, start);
      const f = !end ? "" : n === first ? e.end : at(n + long, end);
      // clocks going forward can push a start past its end
      return { ...e, start: s, end: f && f < s ? s : f, occurrence: date, status: off.includes(date) ? "cancelled" : e.status };
    });
}
const byTime = (a, b) => startMs(a) - startMs(b) || order(a.title, b.title) || order(a.uuid, b.uuid);
/** Everything not over by from, and starting before to when there is one, each time of a repeating event on its own. */
const between = (events, from, to, today = from) => events
  .flatMap((e) => times(e, from, to || Math.max(today, startMs(e)) + AHEAD_DAYS * DAY))
  .filter((e) => endMs(e) >= from && (!to || startMs(e) < to))
  .sort(byTime);
/** How it repeats, in words. */
function repeatWords(e) {
  if (!e.repeats) return "";
  const r = parts(e.repeats);
  const unit = { DAILY: "day", WEEKLY: "week", MONTHLY: "month", YEARLY: "year" }[r.freq];
  const days = r.freq === "WEEKLY" ? r.byday.map((d) => SHORT[WEEK.indexOf(d)]).join(", ") : r.byday.map((d) => `the ${{ "-1": "last", 1: "first", 2: "second", 3: "third", 4: "fourth", 5: "fifth" }[d.slice(0, -2)]} ${LONG[WEEK.indexOf(d.slice(-2))]}`).join("");
  return `Every ${r.every > 1 ? `${r.every} ${unit}s` : unit}${days ? ` on ${days}` : ""}${r.until ? ` until ${r.until}` : ""}`;
}
/** Dates named under "not on" or "cancelled on" that it does not happen on anyway, so a slip is noticed. */
const strayDates = (e) => (e.repeats ? [...new Set([...(datesOf(e.skip) || []), ...(datesOf(e.cancelledOn) || [])])].filter((d) => !daysOf(e.repeats, said(e.start, e.timeZone).slice(0, 10), dayNo(d), dayNo(d)).length).sort(order) : []);

const zoneOf = (ctx) => { const z = text(ctx.settings.timeZone); return known(z) ? z : "UTC"; };
const newId = (ctx, kind) => `${kind}-${ctx.now().toString(36)}-${randomBytes(6).toString("hex")}`;

/** Events in time order with their venue in place of its uuid. */
async function views(ctx) {
  const venues = Object.fromEntries((await ctx.entities.list("venue")).map((v) => [v.uuid, v]));
  return (await ctx.entities.list("event"))
    .map((e) => view(e, venues))
    .sort(byTime);
}
function view(e, venues) {
  const v = venues[e.venue];
  return {
    uuid: e.uuid, title: e.title, start: e.start, end: e.end || "", allDay: isDate(e.start), timeZone: e.timeZone, status: e.status,
    venue: v ? { uuid: v.uuid, name: v.name, room: v.room || "", address: v.address || "", mapUrl: v.mapUrl || "" } : null,
    category: e.category || "", group: e.group || "", page: e.page || "", description: e.description || "", sequence: e.sequence || 0, updated: e.updated,
    repeats: e.repeats || "", skip: e.skip || "", cancelledOn: e.cancelledOn || "", occurrence: "",
  };
}
const venueLine = (v) => (v ? [v.name, v.room, v.address].filter(Boolean).join(", ") : "");

// ---- iCalendar (RFC 5545) ----
const icsText = (s) => String(s).replace(/\\/g, "\\\\").replace(/;/g, "\\;").replace(/,/g, "\\,").replace(/\r\n|\r|\n/g, "\\n");
/** A line is at most 75 bytes; a longer one goes on after a space, never cut inside a character. */
function fold(line) {
  let out = "";
  let bytes = 0;
  for (const ch of line) {
    const n = new TextEncoder().encode(ch).length;
    if (bytes + n > 75) { out += "\r\n "; bytes = 1; }
    out += ch;
    bytes += n;
  }
  return out;
}
const icsTime = (iso) => iso.replace(/\.\d+Z$/, "Z").replace(/[-:]/g, "");
/**
 * One calendar. A repeating event is written out date by date, each with an id of its own, instead of as a rule: the
 * apps differ on rules, exceptions and clock changes, and all of them read a plain event the same way.
 */
function calendar(events, name, host, links) {
  const lines = ["BEGIN:VCALENDAR", "VERSION:2.0", "PRODID:-//HAXcms//Events//EN", "CALSCALE:GREGORIAN", "METHOD:PUBLISH", `X-WR-CALNAME:${icsText(name)}`, "REFRESH-INTERVAL;VALUE=DURATION:PT6H", "X-PUBLISHED-TTL:PT6H"];
  for (const e of events) {
    lines.push("BEGIN:VEVENT", `UID:${icsText(e.uuid)}${e.occurrence ? `-${e.occurrence.replace(/-/g, "")}` : ""}@${host}`, `DTSTAMP:${icsTime(e.updated)}`, `SEQUENCE:${e.sequence}`);
    if (e.allDay) lines.push(`DTSTART;VALUE=DATE:${e.start.replace(/-/g, "")}`, `DTEND;VALUE=DATE:${nextDay(e.end || e.start).replace(/-/g, "")}`);
    else { lines.push(`DTSTART:${icsTime(e.start)}`); if (e.end) lines.push(`DTEND:${icsTime(e.end)}`); }
    lines.push(`SUMMARY:${icsText(e.status === "postponed" ? `Postponed: ${e.title}` : e.title)}`);
    // iCalendar has no "postponed": tentative is its nearest
    lines.push(`STATUS:${{ scheduled: "CONFIRMED", cancelled: "CANCELLED" }[e.status] || "TENTATIVE"}`);
    if (e.venue) lines.push(`LOCATION:${icsText(venueLine(e.venue))}`);
    if (e.description) lines.push(`DESCRIPTION:${icsText(e.description)}`);
    if (e.category) lines.push(`CATEGORIES:${icsText(e.category)}`);
    if (links[e.page]) lines.push(`URL:${links[e.page]}`);
    lines.push("END:VEVENT");
  }
  lines.push("END:VCALENDAR", "");
  return lines.map(fold).join("\r\n");
}

/** A name as part of a file name, with a short hash when it lost something on the way or another name has the plain one. */
function slug(name, hashed = false) {
  const low = name.replace(/[A-Z]/g, (c) => c.toLowerCase());
  const s = low.replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "").slice(0, 40).replace(/-$/, "");
  if (!hashed && s === low.replace(/ /g, "-")) return s;
  let h = 0x811c9dc5;
  for (const b of new TextEncoder().encode(name)) h = Math.imul(h ^ b, 0x01000193) >>> 0;
  return `${s ? `${s}-` : ""}${h.toString(16).padStart(8, "0")}`;
}

/** Pages a visitor can open, as id -> address. A link to any other would give away a page that is not published. */
async function pageLinks(ctx) {
  return Object.fromEntries((await ctx.entities.list("page", { listed: true })).map((p) => [p.id, ctx.site.url + String(p.slug || p.id).replace(/^\/+/, "")]));
}

/** Write events.json and every calendar. Called after each change and on a rebuild, so they never lag behind. */
async function writeFiles(ctx) {
  // an import writes them once, after everything it adds. The transaction says so too, for a hook run in another process
  if (importing.has(String(ctx.site.id)) || ctx.transaction.origin === "eventsImport") return;
  const since = ctx.now() - KEEP_PAST_DAYS * DAY;
  const written = await views(ctx);
  const events = between(written, since, 0, ctx.now());
  const site = (await ctx.entities.get("site")) || {};
  const title = text(site.title) || "Events";
  const links = await pageLinks(ctx);
  const host = String(ctx.site.id);
  const feeds = [];
  const kept = await ctx.storage.read("feeds");
  const before = Array.isArray(kept) ? kept : [];
  for (const kind of ["group", "category"]) {
    for (const name of [...new Set(events.map((e) => e[kind]).filter(Boolean))].sort(order)) {
      // an address people subscribed to never changes, and never becomes another group's
      const had = before.find((f) => f.kind === kind && f.name === name);
      const plain = `events-${kind}-${slug(name)}.ics`;
      feeds.push(had || { kind, name, file: [...before, ...feeds].some((f) => f.file === plain) ? `events-${kind}-${slug(name, true)}.ics` : plain });
    }
  }
  const all = [...feeds, ...before.filter((f) => !feeds.some((g) => g.file === f.file))];
  if (JSON.stringify(all) !== JSON.stringify(before)) await ctx.storage.write("feeds", all);
  // a calendar is read away from the site: a link in it is a whole address, or left out
  const whole = ctx.site.hasUrl !== false ? links : {};
  await ctx.files.writeManaged("events.ics", calendar(events, title, host, whole));
  for (const f of all) await ctx.files.writeManaged(f.file, calendar(events.filter((e) => e[f.kind] === f.name), `${title}: ${f.name}`, host, whole));
  const each = new Map();
  for (const e of events) { if (!each.has(e.uuid)) each.set(e.uuid, []); each.get(e.uuid).push(e); }
  const shown = written.map((e) => {
    const own = each.get(e.uuid);
    if (!own) return null;
    return { ...e, link: links[e.page] ? links[e.page].slice(ctx.site.url.length) : "", ...(e.repeats ? { times: own.map((x) => ({ occurrence: x.occurrence, start: x.start, end: x.end, status: x.status })) } : {}) };
  }).filter(Boolean);
  await ctx.files.writeManaged("events.json", JSON.stringify({ timeZone: zoneOf(ctx), feeds: [{ kind: "all", name: "", file: "events.ics" }, ...feeds], events: shown }));
}

/** One event or venue as it will be kept, or a message saying what is wrong. The rules every writer is held to. */
async function checked(ctx, kind, r, previous) {
  const limit = (k, max) => text(r[k]).slice(0, max);
  if (kind === "venue") {
    const v = { uuid: String(r.uuid), name: limit("name", 200), room: limit("room", 100), address: limit("address", 300), mapUrl: limit("mapUrl", 1000) };
    if (!v.name) return { message: "Give the venue a name" };
    if (v.mapUrl && !/^https?:\/\/[^\s"'<>]+$/i.test(v.mapUrl)) return { message: "A map link starts with http:// or https://" };
    const same = (x) => `${x.name}|${x.room || ""}`.toLowerCase();
    if ((await ctx.entities.list("venue")).some((x) => x.uuid !== v.uuid && same(x) === same(v))) return { message: "That venue is already there", status: 409 };
    return { record: v };
  }
  const zone = text(r.timeZone) || zoneOf(ctx);
  if (!known(zone)) return { message: `"${zone.slice(0, 60)}" is not a time zone; use one like America/New_York` };
  const start = when(r.start, zone);
  const end = when(r.end, zone);
  if (!text(r.title)) return { message: "Give the event a title" };
  if (!start) return { message: "Write the start like 2027-01-15 18:00, or 2027-01-15 for an all-day event" };
  if (end === undefined) return { message: "Write the end like 2027-01-15 20:00, or leave it empty" };
  if (end && isDate(end) !== isDate(start)) return { message: "Write the start and the end the same way, both with a time or both without" };
  if (end && end < start) return { message: "The end is before the start" };
  const status = text(r.status) || "scheduled";
  if (!STATUSES.includes(status)) return { message: `A status is one of ${STATUSES.join(", ")}` };
  const venue = text(r.venue);
  if (venue && !(await ctx.entities.get("venue", venue))) return { message: "That venue is not one of this site's" };
  const page = text(r.page);
  // a page deleted since is no reason to refuse another change
  if (page && page !== (previous || {}).page && !(await ctx.entities.get("page", page))) return { message: "That page is not one of this site's" };
  const rule = ruleOf(r.repeats, start, zone);
  if (rule.message) return rule;
  const skip = datesOf(r.skip);
  const cancelledOn = datesOf(r.cancelledOn);
  if (!skip || !cancelledOn) return { message: "Write dates like 2027-02-12, 2027-02-19" };
  return {
    record: {
      uuid: String(r.uuid), title: limit("title", 200), start, end: end || "", timeZone: zone, status, venue, category: limit("category", 100), group: limit("group", 100), page,
      description: limit("description", 5000), repeats: rule.rule, skip: rule.rule ? skip.join(", ") : "", cancelledOn: rule.rule ? cancelledOn.join(", ") : "", sequence: previous ? (Number(previous.sequence) || 0) + 1 : 0, updated: new Date(ctx.now()).toISOString(),
    },
  };
}
async function guard(ctx) {
  const c = await checked(ctx, ctx.entityType, ctx.subject, ctx.previous);
  return c.record || ctx.veto(c.message, c.status || 422);
}
async function save(ctx, kind, record) {
  const r = await ctx.entities.save(kind, record);
  return r.veto ? bad(r.veto.status || 422, r.veto.message) : r.record;
}
/** save() for a list: what it would answer for each, in order, with the file the kind is kept in written once. */
async function saveAll(ctx, kind, records) {
  if (!records.length) return [];
  // a HAXcms from before saveMany saves them one by one
  if (!ctx.entities.saveMany) {
    const out = [];
    for (const record of records) out.push(await save(ctx, kind, record));
    return out;
  }
  return (await ctx.entities.saveMany(kind, records)).map((r) => (r.veto ? bad(r.veto.status || 422, r.veto.message) : r.record));
}
const FIELDS = {
  event: ["title", "start", "end", "timeZone", "status", "venue", "category", "group", "page", "description", "repeats", "skip", "cancelledOn"],
  venue: ["name", "room", "address", "mapUrl"],
};
const picked = (kind, body) => Object.fromEntries(FIELDS[kind].filter((k) => body && body[k] !== undefined && body[k] !== null).map((k) => [k, text(body[k])]));
async function create(ctx, kind, body) {
  // start and title are asked for in the hook's words, so an empty one is passed on
  const base = kind === "event" ? { title: "", start: "" } : { name: "" };
  return save(ctx, kind, { uuid: newId(ctx, kind), ...base, ...picked(kind, body) });
}
async function update(ctx, kind, id, body) {
  const now = await ctx.entities.get(kind, String(id));
  if (!now) return bad(404, `No such ${kind}`);
  return save(ctx, kind, { ...now, ...picked(kind, body) });
}
async function remove(ctx, kind, id) {
  if (!(await ctx.entities.get(kind, String(id)))) return bad(404, `No such ${kind}`);
  const r = await ctx.entities.delete(kind, String(id));
  return r && r.veto ? bad(r.veto.status || 409, r.veto.message) : { deleted: true };
}
/** Cancel an event, or one date of one that repeats. */
async function cancel(ctx, id, date) {
  if (!date) return update(ctx, "event", id, { status: "cancelled" });
  const e = await ctx.entities.get("event", String(id));
  if (!e) return bad(404, "No such event");
  const one = { ...e, skip: e.skip || "", cancelledOn: date };
  if (!isDate(date) || !e.repeats || strayDates(one).includes(date) || (datesOf(one.skip) || []).includes(date)) return bad(422, `It does not happen on ${date.slice(0, 40)}`);
  return update(ctx, "event", id, { cancelledOn: `${e.cancelledOn || ""} ${date}` });
}
/** The form's fields about repeating as a rule, or a message. The rule itself is checked where every writer's is. */
function formRule(f, zone) {
  const freq = text(f.freq);
  const start = when(f.start, zone);
  // without a start there is nothing to repeat from, which the event's own check says
  if (freq === "" || !start) return { rule: "" };
  const every = text(f.every) || "1";
  if (!/^\d{1,2}$/.test(every) || Number(every) < 1) return { message: "Repeat every 1 to 99" };
  const first = said(start, zone).slice(0, 10);
  const own = WEEK[weekday(dayNo(first))];
  const named = text(f.days).split(/[ \t\r\n,;]+/).filter(Boolean).map((d) => LONG.findIndex((l) => d.length > 1 && l.toLowerCase().startsWith(d.toLowerCase())));
  if (named.includes(-1)) return { message: "Write the days like Mon, Wed" };
  if (named.length && freq !== "WEEKLY") return { message: "Days go with every week; leave them empty otherwise" };
  const until = text(f.until);
  if (until && !isDate(until)) return { message: "Write the last date like 2027-05-01" };
  const byday = { WEEKLY: named.map((d) => WEEK[d]).join(","), MONTHLYDAY: `${nth(first)}${own}`, MONTHLYLAST: `-1${own}` }[freq] || "";
  return { rule: `FREQ=${freq.startsWith("MONTHLY") ? "MONTHLY" : freq};INTERVAL=${every}${byday ? `;BYDAY=${byday}` : ""}${until ? `;UNTIL=${until}` : ""}` };
}
/**
 * What an agent over MCP may write. Nobody is asked before each call there, so it adds and changes, and never takes an
 * event or one of its dates away: how it repeats, its status and its dates off are a person's once it exists.
 */
const AGENT_ADDS = ["title", "start", "end", "timeZone", "venue", "category", "group", "page", "description", "repeats", "skip"];
const AGENT_CHANGES = ["title", "start", "end", "timeZone", "venue", "category", "group", "page", "description"];
function forAgent(body, may) {
  const b = body && typeof body === "object" ? body : {};
  const no = Object.keys(b).filter((k) => !may.includes(k) && !(k === "tentative" && may === AGENT_ADDS)).sort(order);
  if (no.length) return { refused: bad(422, `Agents can't set ${no.slice(0, 5).map((k) => k.slice(0, 40)).join(", ")}. Cancelling an event, taking dates away and deleting are done by a person, on the Events screen`) };
  return { body: Object.fromEntries(Object.entries(b).filter(([k]) => may.includes(k))) };
}
/** A kept rule as the form's fields. */
function ruleForm(rule) {
  if (!rule) return { freq: "", every: 1, days: "", until: "" };
  const r = parts(rule);
  const monthly = r.freq === "MONTHLY" && r.byday.length ? (r.byday[0].startsWith("-1") ? "MONTHLYLAST" : "MONTHLYDAY") : r.freq;
  return { freq: monthly, every: r.every, days: r.freq === "WEEKLY" ? r.byday.map((d) => SHORT[WEEK.indexOf(d)]).join(", ") : "", until: r.until };
}
/** "event:<uuid>" and "venue:<uuid>": how the screen names its rows. */
const rowOf = (v) => { const m = /^(event|venue):(.+)$/.exec(text(v)); return m ? { kind: m[1], id: m[2] } : null; };
const idsOf = (req) => (req.body && Array.isArray(req.body.ids) ? req.body.ids : []).map(rowOf).filter(Boolean);

// ---- importing: the file waits in a private store, is read again for every view of the review, and nothing is an event until it is accepted ----
const importing = new Set();
const SHOWN = 60;
const pad = (list, max = SHOWN) => list.slice(0, max);
const helpers = {
  isDate, known, when, said, ruleOf, nextDay,
  dayBefore: (date) => dateOf(dayNo(date) - 1),
  later: (t, seconds) => (isDate(t) ? dateOf(dayNo(t) + Math.floor(seconds / 86400)) : new Date(Date.parse(t) + seconds * 1000).toISOString()),
};
/** An imported event's id is made from what the file calls it, so importing it again finds it. */
const keyOf = (kind, s) => `${kind}-${createHash("sha256").update(s).digest("hex").slice(0, 24)}`;
/** The rows of a file, or a message saying why there are none. */
function readRows(draft, how) {
  if (/^[\s\uFEFF]*BEGIN:VCALENDAR/i.test(draft.text)) {
    const rows = fromIcs(draft.text, how, helpers);
    return rows.length ? { rows: rows.map(look), dates: null } : { message: "There are no events in that calendar" };
  }
  const table = csvRows(draft.text);
  const found = columnsOf(table);
  if (!found) return { message: "Its first row has to name the columns, with at least Title and Date" };
  const at = found.at.date === undefined ? found.at.start : found.at.date;
  const dates = datesIn(table.slice(found.row + 1).map((r) => r.cells[at] || ""));
  const rows = fromCsv(table, found, { ...how, dates: how.dates || dates || "mdy" }, helpers);
  return rows.length ? { rows: rows.map(look), dates } : { message: "There is nothing under its column names" };
}
/** What the file says, what of it is here already, and what a person has to decide. f: the review form's values. */
async function review(ctx, draft, f) {
  const zone = known(text(f.zone)) ? text(f.zone) : zoneOf(ctx);
  const dates = ["mdy", "dmy"].includes(f.dates) ? f.dates : "";
  const read = readRows(draft, { zone, dates, today: said(new Date(ctx.now()).toISOString(), zone).slice(0, 10) });
  if (read.message) return read;
  const { rows } = read;
  const events = await ctx.entities.list("event");
  const byId = new Map(events.map((e) => [e.uuid, e]));
  const venues = await venuesByName(ctx);
  const called = (v) => [v.name, v.room].filter(Boolean).join(", ");
  const questions = [];
  // ---- places: one that is here by that name is that one; one that looks like another is asked about ----
  const places = [];
  for (const e of rows) {
    if (e.error || e.venue === "") continue;
    const key = plain(`${e.venue} ${e.room}`);
    let p = places.find((x) => x.key === key);
    if (!p) { p = { key, name: Array.from(e.venue).slice(0, 200).join(""), room: Array.from(e.room).slice(0, 100).join(""), address: Array.from(e.address).slice(0, 300).join(""), use: null }; places.push(p); }
    e.place = p;
  }
  places.forEach((p, i) => {
    const here = venues.find((v) => plain(`${v.name} ${v.room || ""}`) === p.key) || (p.room ? null : venues.find((v) => plain(venueLine(v)) === p.key));
    if (here) { p.use = here.uuid; return; }
    const near = [
      ...venues.filter((v) => (p.room ? plain(v.room || "") === plain(p.room) && alike(v.name, p.name) : alike(called(v), p.name))).map((v) => [v.uuid, `Same as ${called(v)}`]),
      ...places.slice(0, i).map((x, j) => [x, j]).filter(([x]) => !x.use && plain(x.room) === plain(p.room) && alike(x.name, p.name)).map(([x, j]) => [`place${j}`, `Same as ${called(x)}, also in this file`]),
    ];
    if (!near.length) return;
    const property = `venue${i}`;
    const given = text(f[property]);
    const options = { "": "Choose", new: `A new venue, ${called(p)}`, ...Object.fromEntries(near) };
    p.choice = Object.hasOwn(options, given) ? given : "";
    questions.push({ property, title: `Venue: ${called(p)}`, options, value: p.choice, open: p.choice === "" });
    if (p.choice !== "" && p.choice !== "new") p.use = p.choice.startsWith("place") ? places[Number(p.choice.slice(5))] : p.choice;
  });
  // ---- groups: only a slip is asked about ----
  const groups = [...new Set(rows.filter((e) => !e.error && e.group).map((e) => e.group))];
  const named = [...new Set(events.map((e) => e.group).filter(Boolean))].sort(order);
  groups.forEach((g, i) => {
    if (named.includes(g)) return;
    const near = [...named, ...groups.slice(0, i)].filter((x) => plain(x) === plain(g) || typo(x, g));
    if (!near.length) return;
    const property = `group${i}`;
    const options = { "": "Choose", new: `A group of its own, ${g}`, ...Object.fromEntries(near.map((x) => [`is:${x}`, `Same as ${x}`])) };
    const given = text(f[property]);
    const value = Object.hasOwn(options, given) ? given : "";
    questions.push({ property, title: `Group: ${g}`, options, value, open: value === "" });
    if (value.startsWith("is:")) for (const e of rows) if (e.group === g) e.group = value.slice(3);
  });
  // ---- each event: new, changed, the same, or not to be added ----
  const today = ctx.now();
  const seen = new Set();
  const host = String(ctx.site.id);
  const whole = (p) => (p.use && typeof p.use === "object" ? whole(p.use) : p);
  for (const e of rows) {
    e.what = "error";
    if (e.error) continue;
    const mine = /^(event-[a-z0-9-]+?)(?:-(\d{8}))?@(.+)$/.exec(e.id);
    if (mine && mine[3] === host && mine[2] && byId.has(mine[1])) { e.what = "out"; e.flags = ["One date of an event that is here already"]; continue; }
    let before = mine && mine[3] === host ? byId.get(mine[1]) : null;
    let mark = "";
    if (!before) {
      // without an id of its own, an event is known by its title, day and group
      const like = `${plain(e.title)}|${said(when(e.start, e.zone) || "", e.zone).slice(0, 10)}|${plain(e.group)}`;
      const same = `${like}|${e.start}|${e.end}|${e.place ? e.place.key : ""}`;
      if (e.id === "" && seen.has(same)) { e.what = "out"; e.flags = ["In the file twice"]; continue; }
      seen.add(same);
      let n = 1;
      do mark = keyOf("event", e.id === "" ? `${like}|${n++}` : `id|${e.id}`); while (e.id === "" && seen.has(mark));
      if (seen.has(mark)) { e.what = "out"; e.flags = ["In the file twice"]; continue; }
      seen.add(mark);
      before = byId.get(mark);
    }
    const given = {};
    for (const [k, v] of Object.entries({ title: e.title, start: e.start, end: e.end, status: e.status, group: e.group, category: e.category, description: e.description, repeats: e.repeats, skip: e.skip, cancelledOn: e.cancelledOn })) if (v !== "") given[k] = v;
    given.timeZone = e.zone;
    // what the file leaves empty stays as it is here
    const wanted = { uuid: mark, title: "", start: "", ...(before || {}), ...given };
    // an event that moved keeps no end from its old day
    if (before && !given.end && when(given.start, e.zone) !== before.start) wanted.end = "";
    const place = e.place ? whole(e.place) : null;
    if (place) wanted.venue = typeof place.use === "string" ? place.use : "";
    const c = await checked(ctx, "event", wanted, before || null);
    if (c.message) { e.error = c.message; continue; }
    e.record = c.record;
    if (place && typeof place.use !== "string") e.newPlace = place;
    const over = endMs(c.record) < today && !c.record.repeats;
    if (before) {
      const changes = [["title", "title"], ["start", "start"], ["end", "end"], ["timeZone", "time zone"], ["status", "status"], ["venue", "venue"], ["group", "group"], ["category", "category"], ["description", "description"], ["repeats", "how it repeats"], ["skip", "dates left out"], ["cancelledOn", "dates cancelled"]].filter(([k]) => (k === "venue" && e.newPlace) || (c.record[k] || "") !== (before[k] || "")).map(([, name]) => name);
      e.what = changes.length ? "update" : "same";
      if (changes.length) e.flags.unshift(`Changes its ${changes.join(", ")}`);
    } else if (over && f.past !== "keep") { e.what = "out"; e.flags.unshift("Over already"); } else { e.what = "new"; if (over) e.flags.unshift("Over already"); }
  }
  return { rows, questions, names: Object.fromEntries(venues.map((v) => [v.uuid, called(v)])), dates: read.dates, chosen: { zone, dates: dates || read.dates || "mdy", past: f.past === "keep" ? "keep" : "" } };
}
const LABELS = { new: "New", update: "Update", same: "No change", out: "Left out", error: "Can't be added" };
const count = (n, one, many = `${one}s`) => `${n} ${n === 1 ? one : many}`;
/** The review, as a screen. */
async function reviewScreen(ctx, draft, q) {
  const r = await review(ctx, draft, q);
  const name = Array.from(text(draft.name)).slice(0, 100).join("") || "the file";
  const discard = { id: "discard-import", label: "Discard this import", icon: "icons:close", operation: "eventsImportDiscard" };
  const screen = { title: "Review the import", description: `Nothing from ${name} is on the site yet. Look it over, then add it.` };
  if (r.message) return { ...screen, query: {}, blocks: [{ type: "notice", level: "error", text: `${name} can't be imported. ${r.message}` }, { type: "actions", items: [discard] }] };
  const n = (what) => r.rows.filter((e) => e.what === what).length;
  const open = r.questions.filter((x) => x.open).length;
  const flagged = r.rows.filter((e) => ["new", "update"].includes(e.what) && e.flags.some((x) => !x.startsWith("Changes its"))).length;
  const fields = [{ property: "zone", title: "Times are in", description: "For times the file gives no zone for, such as America/New_York", inputMethod: "textfield" }];
  if (r.dates !== null) fields.push({ property: "dates", title: "Dates like 3/4/2027 are", inputMethod: "select", options: { mdy: "Month first, March 4", dmy: "Day first, 3 April" } });
  fields.push({ property: "past", title: "Events that are over", inputMethod: "select", options: { "": "Leave them out", keep: "Add them too" } });
  for (const x of pad(r.questions)) fields.push({ property: x.property, title: x.title, description: "It looks like one that is here already", inputMethod: "select", options: x.options });
  const values = { ...r.chosen, ...Object.fromEntries(pad(r.questions).map((x) => [x.property, x.value])) };
  const pageSize = Math.min(100, Math.max(1, Math.trunc(Number(q.pageSize)) || 50));
  const page = Math.min(Math.max(1, Math.ceil(r.rows.length / pageSize)), Math.max(1, Math.trunc(Number(q.page)) || 1));
  // what needs a look comes first, in the file's own order
  const first = (e) => (e.what === "error" ? 0 : ["new", "update"].includes(e.what) && e.flags.length ? 1 : 2);
  const rows = r.rows.map((e, i) => ({ e, i })).sort((a, b) => first(a.e) - first(b.e) || a.i - b.i);
  const place = (e) => (!e.place ? "" : e.newPlace ? `${[e.newPlace.name, e.newPlace.room].filter(Boolean).join(", ")} (new)` : r.names[e.record ? e.record.venue : ""] || [e.venue, e.room].filter(Boolean).join(", "));
  const notices = [];
  if (r.dates === "" && !q.dates) notices.push({ type: "notice", level: "warning", text: "Nothing in the file says whether 3/4/2027 is March 4 or 3 April. Check that the dates below are right." });
  if (open) notices.push({ type: "notice", level: "warning", text: `Choose for ${count(open, "name")} below that may be one you already have.` });
  return {
    ...screen,
    query: { ...values, page, pageSize },
    blocks: [
      { type: "stats", items: [{ label: "New", value: n("new"), level: "success" }, { label: "Updates", value: n("update"), level: "info" }, { label: "No change", value: n("same") }, { label: "To check", value: flagged, level: flagged ? "warning" : "info" }, { label: "Left out", value: n("out") }, { label: "Can't be added", value: n("error"), level: n("error") ? "error" : "info" }] },
      ...notices,
      { type: "filters", fields, values },
      {
        type: "table", caption: "What is in the file", rowKey: "row", select: true, empty: "Nothing.",
        columns: [{ key: "what", label: "What happens" }, { key: "title", label: "Event" }, { key: "start", label: "Starts" }, { key: "end", label: "Ends" }, { key: "venue", label: "Venue" }, { key: "group", label: "Group" }, { key: "status", label: "Status" }, { key: "check", label: "To check" }],
        rows: rows.slice((page - 1) * pageSize, page * pageSize).map(({ e, i }) => ({ row: i, what: LABELS[e.what], title: e.title, start: e.record ? said(e.record.start, e.record.timeZone) : e.start, end: e.record ? said(e.record.end, e.record.timeZone) : e.end, venue: place(e), group: e.group, status: e.record ? e.record.status : e.status, check: [e.error, ...e.flags, e.record ? repeatWords(e.record) : ""].filter(Boolean).join(". ") })),
        paging: { page, pageSize, total: r.rows.length, pageSizes: [25, 50, 100] },
      },
      { type: "actions", items: [
        { id: "accept-import", label: `Add ${count(n("new") + n("update"), "event")} to the site`, icon: "icons:check", variant: "primary", operation: "eventsImportAccept", filters: true },
        { id: "accept-checked", label: "Add only what is checked", icon: "icons:done-all", operation: "eventsImportAccept", filters: true, selection: "required" },
        discard,
      ] },
    ],
  };
}
/** Put what was reviewed on the site: new venues first, then events. ids: only these rows. */
async function acceptImport(ctx, draft, f, ids) {
  const r = await review(ctx, draft, f);
  if (r.message) return bad(422, r.message);
  const open = r.questions.filter((x) => x.open);
  if (open.length) return bad(422, `Choose first: ${pad(open, 5).map((x) => x.title).join("; ")}`);
  const only = ids ? new Set(ids.map(Number)) : null;
  const wanted = r.rows.filter((e, i) => ["new", "update"].includes(e.what) && (!only || only.has(i)));
  if (!wanted.length) return bad(422, "None of that is new or changed");
  const site = String(ctx.site.id);
  if (importing.has(site)) return bad(409, "Another import is being added; try again in a moment");
  const done = { new: 0, update: 0, venues: 0 };
  const failed = [];
  importing.add(site);
  try {
    // the new venues first, so an event names one that is there
    const places = [...new Set(wanted.map((e) => e.newPlace).filter(Boolean))];
    const venues = [];
    for (const at of places) {
      const id = keyOf("venue", at.key);
      // one that had this name and was given another since stays as it is
      venues.push({ uuid: (await ctx.entities.get("venue", id)) ? newId(ctx, "venue") : id, name: at.name, room: at.room, address: at.address });
    }
    for (const [i, v] of (await saveAll(ctx, "venue", venues)).entries()) {
      if (v.body) places[i].error = v.body.error;
      else { places[i].made = v.uuid; done.venues++; }
    }
    const ready = wanted.filter((e) => !e.newPlace?.error);
    const saved = new Map((await saveAll(ctx, "event", ready.map((e) => (e.newPlace ? { ...e.record, venue: e.newPlace.made } : e.record)))).map((r, i) => [ready[i], r]));
    for (const e of wanted) {
      const error = e.newPlace?.error || saved.get(e).body?.error;
      if (error) failed.push(`${e.title}: ${error}`);
      else done[e.what]++;
    }
  } finally {
    importing.delete(site);
  }
  await writeFiles(ctx);
  await ctx.storage.write("import", {});
  const given = [done.new ? `Added ${count(done.new, "event")}` : "", done.update ? `updated ${done.update}` : "", done.venues ? `added ${count(done.venues, "venue")}` : ""].filter(Boolean).join(", ");
  return { message: `${given.charAt(0).toUpperCase()}${given.slice(1) || "Nothing was added"}${failed.length ? `. ${failed.length} could not be: ${pad(failed, 3).join("; ")}` : ""}` };
}
// ---- the views plugin ----
const VIEW_FIELDS = [
  { name: "title", title: "Title", type: "text" }, { name: "start", title: "Starts", type: "date" }, { name: "end", title: "Ends", type: "date" },
  { name: "venue", title: "Venue", type: "text" }, { name: "status", title: "Status", type: "text" }, { name: "group", title: "Group", type: "text" }, { name: "category", title: "Category", type: "text" },
  { name: "description", title: "Description", type: "text" }, { name: "timeZone", title: "Time zone", type: "text" }, { name: "url", title: "Link", type: "link" }, { name: "page", title: "Page about it", type: "page", show: false },
];
/** Every event for a view, and each time of one that repeats, as far back and ahead as the calendars go. */
async function viewRecords(ctx) {
  const since = ctx.now() - KEEP_PAST_DAYS * DAY;
  const links = await pageLinks(ctx);
  const all = (await views(ctx)).flatMap((e) => (e.repeats ? between([e], since, 0, ctx.now()) : [e])).sort(byTime);
  return all.map((e) => ({
    id: e.occurrence ? `${e.uuid}-${e.occurrence}` : e.uuid, title: e.title, start: e.start, end: e.end, venue: e.venue ? [e.venue.name, e.venue.room].filter(Boolean).join(", ") : "", status: e.status,
    group: e.group, category: e.category, description: e.description, timeZone: e.timeZone, url: links[e.page] ? links[e.page].slice(ctx.site.url.length) : "", page: links[e.page] ? e.page : "",
  }));
}
const draftOf = async (ctx) => { const d = await ctx.storage.read("import"); return d && typeof d.text === "string" ? d : null; };

const plugin = {
  contracts: {
    "views.source": {
      /**
       * Implements contract views.source, operation describe.
       *
       * Offers the site's events to views, in place of what the entity's own fields would say.
       *
       * @param {object} ctx
       * @returns {Promise<object>}  { title, sources }
       */
      describe: async () => ({ title: "Events", sources: [{ id: "event", title: "Events", fields: VIEW_FIELDS }] }),
      /**
       * Implements contract views.source, operation records.
       *
       * Every event with its venue's name, each time of a repeating one on its own, in time order.
       *
       * @param {object} ctx
       * @returns {Promise<object>}  { records }
       */
      records: async (ctx) => ({ records: await viewRecords(ctx) }),
    },
    "views.display": {
      /**
       * Implements contract views.display, operation describe.
       *
       * Offers the month and the agenda of the event-schedule block to any view with a date.
       *
       * @param {object} ctx
       * @returns {Promise<object>}  { title, displays }
       */
      describe: async () => ({ title: "Events", displays: [["month", "Month calendar"], ["agenda", "Agenda by day"]].map(([id, title]) => ({ id, title, element: "event-schedule", attributes: { layout: id }, needs: ["date"], whole: true })) }),
    },
  },
  hooks: {
    /**
     * Implements hook config.before.save.
     *
     * Refuses a time zone that is not a known one.
     *
     * @param {object} ctx  ctx.subject: the settings being saved (values).
     * @returns {Promise<object>}  the settings, or a veto.
     */
    "config.before.save": async (ctx) => {
      const z = text(ctx.subject.values.timeZone);
      return z && !known(z) ? ctx.veto(`"${z}" is not a time zone; use one like America/New_York`, 422) : ctx.subject;
    },
    /**
     * Implements hook config.after.save.
     *
     * Writes the files again, which name the site's time zone.
     *
     * @param {object} ctx
     * @returns {Promise<void>}
     */
    "config.after.save": async (ctx) => { if (ctx.site) await writeFiles(ctx); },
    /**
     * Implements hook entity.before.create.
     *
     * Holds a new event or venue to the rules, whoever writes it: a title and a real time, an end that is not before the
     * start, a known zone, status, venue and page; a venue's name only once.
     *
     * @param {object} ctx  ctx.subject: the record; ctx.entityType: event or venue.
     * @returns {Promise<object>}  the record as it is kept, or a veto.
     */
    "entity.before.create": guard,
    /**
     * Implements hook entity.before.update.
     *
     * The same rules for a change; an event's sequence goes up, so subscribed calendars take the newer version.
     *
     * @param {object} ctx  ctx.subject: the record as changed; ctx.previous: as stored.
     * @returns {Promise<object>}  the record as it is kept, or a veto.
     */
    "entity.before.update": guard,
    /**
     * Implements hook entity.before.delete.
     *
     * Keeps a venue that events still name.
     *
     * @param {object} ctx  ctx.subject: the venue.
     * @returns {Promise<object>}  the venue, or a veto.
     */
    "entity.before.delete": async (ctx) => {
      const n = (await ctx.entities.list("event")).filter((e) => e.venue === ctx.subject.uuid).length;
      return n ? ctx.veto(`${n} ${n === 1 ? "event uses" : "events use"} this venue`, 409) : ctx.subject;
    },
    /**
     * Implements hook entity.after.create.
     *
     * Writes the files again after an event or a venue was added.
     *
     * @param {object} ctx
     * @returns {Promise<void>}
     */
    "entity.after.create": async (ctx) => writeFiles(ctx),
    /**
     * Implements hook entity.after.update.
     *
     * Writes the files again after an event or a venue changed.
     *
     * @param {object} ctx
     * @returns {Promise<void>}
     */
    "entity.after.update": async (ctx) => writeFiles(ctx),
    /**
     * Implements hook entity.after.delete.
     *
     * Writes the files again after an event or a venue was deleted.
     *
     * @param {object} ctx
     * @returns {Promise<void>}
     */
    "entity.after.delete": async (ctx) => writeFiles(ctx),
    /**
     * Implements hook rebuild.after.
     *
     * Writes events.json and the calendars with everything else the site generates, static publishes included.
     *
     * @param {object} ctx
     * @returns {Promise<void>}
     */
    "rebuild.after": async (ctx) => { if (ctx.site) await writeFiles(ctx); },
    /**
     * Implements hook describe.before.
     *
     * Adds a schema.org Event for each coming event the page is about or shows in an event-schedule block, the next time
     * of one that repeats. Tentative events are left out: they are not announced as happening.
     *
     * @param {object} ctx  ctx.subject: { page: { id, slug } or null, graph }.
     * @returns {Promise<object|undefined>}  the subject with the events added.
     */
    "describe.before": async (ctx) => {
      const s = ctx.subject;
      if (!s.page) return undefined;
      const page = await ctx.entities.get("page", s.page.id);
      const blocks = [];
      for (const m of String((page && page.content) || "").matchAll(/<event-schedule\b((?:[^>"']|"[^"]*"|'[^']*')*)>/gi)) {
        const attr = (name) => { const a = new RegExp(`\\s${name}\\s*=\\s*(?:"([^"]*)"|'([^']*)')`, "i").exec(m[1]); return a ? (a[1] ?? a[2]).replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&amp;/g, "&").trim() : ""; };
        blocks.push({ group: attr("group"), category: attr("category"), event: attr("event") });
      }
      const now = ctx.now();
      const shown = (e) => e.page === s.page.id || blocks.some((b) => (b.event ? b.event === e.uuid : (!b.group || b.group === e.group) && (!b.category || b.category === e.category)));
      // of one that repeats, the next time
      const seen = new Set();
      const events = between((await views(ctx)).filter((e) => e.status !== "tentative" && shown(e)), now).filter((e) => !seen.has(e.uuid) && seen.add(e.uuid)).slice(0, MAX_NODES);
      if (!events.length) return undefined;
      const links = await pageLinks(ctx);
      const status = { scheduled: "EventScheduled", cancelled: "EventCancelled", postponed: "EventPostponed" };
      for (const e of events) {
        const node = { "@type": "Event", ...(ctx.site.hasUrl !== false ? { "@id": `${ctx.site.url}#event-${e.uuid}` } : {}), name: e.title, startDate: e.start, eventStatus: `https://schema.org/${status[e.status]}` };
        if (e.end) node.endDate = e.end;
        if (e.description) node.description = e.description;
        if (e.venue) node.location = { "@type": "Place", name: [e.venue.name, e.venue.room].filter(Boolean).join(", "), address: e.venue.address || e.venue.name };
        if (ctx.site.hasUrl !== false && links[e.page]) node.url = links[e.page];
        s.graph.push(node);
      }
      return s;
    },
  },
  operations: {
    /**
     * Implements operation eventsList.
     *
     * Events in time order with their venues: from now on, or between from and to; one group or category when asked. Each
     * time of a repeating event is one of its own, named by its date in occurrence.
     *
     * @param {object} ctx
     * @param {object} req  req.query { from, to, group, category, limit }.
     * @returns {Promise<object>}  { timeZone, total, events }.
     */
    async eventsList(ctx, req) {
      const q = req.query || {};
      const zone = zoneOf(ctx);
      const from = when(q.from, zone);
      const to = when(q.to, zone);
      if (from === undefined || to === undefined) return bad(422, "Write from and to like 2027-01-15 or 2027-01-15 18:00");
      const ms = (t) => Date.parse(isDate(t) ? when(`${t} 00:00`, zone) : t);
      const after = from ? ms(from) : ctx.now();
      const found = between((await views(ctx)).filter((e) => (!text(q.group) || e.group === text(q.group)) && (!text(q.category) || e.category === text(q.category))), after, to ? ms(to) : 0);
      const limit = Math.min(500, Math.max(1, Math.trunc(Number(q.limit)) || 50));
      return { timeZone: zone, total: found.length, events: found.slice(0, limit) };
    },
    /**
     * Implements operation eventsGet.
     *
     * One event with its venue.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id.
     * @returns {Promise<object>}  the event, or a 404 response.
     */
    async eventsGet(ctx, req) {
      const e = (await views(ctx)).find((x) => x.uuid === req.params.id);
      return e ? { status: 200, body: e } : bad(404, "No such event");
    },
    /**
     * Implements operation eventsCreate.
     *
     * Adds an event.
     *
     * @param {object} ctx
     * @param {object} req  req.body: the event's fields.
     * @returns {Promise<object>}  the stored event, or a 422 response.
     */
    eventsCreate: async (ctx, req) => answer(await create(ctx, "event", req.body)),
    /**
     * Implements operation eventsAgentAdd.
     *
     * Adds an event for an agent over MCP, scheduled, or tentative when it says so.
     *
     * @param {object} ctx
     * @param {object} req  req.body: title, start and the other fields an agent may give, tentative.
     * @returns {Promise<object>}  the event as stored, or a 422 response.
     */
    async eventsAgentAdd(ctx, req) {
      const a = forAgent(req.body, AGENT_ADDS);
      return a.refused || answer(await create(ctx, "event", { ...a.body, status: req.body && req.body.tentative === true ? "tentative" : "scheduled" }));
    },
    /**
     * Implements operation eventsAgentChange.
     *
     * Changes what an event says for an agent over MCP; it can't cancel it, take a date away or change how it repeats.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.body: the fields to change.
     * @returns {Promise<object>}  the event as stored, or a 404/422 response.
     */
    async eventsAgentChange(ctx, req) {
      const a = forAgent(req.body, AGENT_CHANGES);
      return a.refused || answer(await update(ctx, "event", req.params.id, a.body));
    },
    /**
     * Implements operation eventsUpdate.
     *
     * Changes an event; fields left out stay as they are.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id, req.body.
     * @returns {Promise<object>}  the stored event, or a 404/422 response.
     */
    eventsUpdate: async (ctx, req) => answer(await update(ctx, "event", req.params.id, req.body)),
    /**
     * Implements operation eventsCancel.
     *
     * Marks an event cancelled, or one date of a repeating event. It stays in the calendars, so people who subscribed see
     * that it is off.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id; req.body.date for one date.
     * @returns {Promise<object>}  the stored event, or a 404/422 response.
     */
    eventsCancel: async (ctx, req) => answer(await cancel(ctx, req.params.id, text((req.body || {}).date))),
    /**
     * Implements operation eventsDelete.
     *
     * Deletes an event.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id.
     * @returns {Promise<object>}  { deleted: true }, or a 404 response.
     */
    eventsDelete: async (ctx, req) => remove(ctx, "event", req.params.id),
    /**
     * Implements operation eventsVenues.
     *
     * The site's venues by name.
     *
     * @param {object} ctx
     * @returns {Promise<object>}  { venues }.
     */
    eventsVenues: async (ctx) => ({ venues: await venuesByName(ctx) }),
    /**
     * Implements operation eventsVenueCreate.
     *
     * Adds a venue.
     *
     * @param {object} ctx
     * @param {object} req  req.body { name, room, address, mapUrl }.
     * @returns {Promise<object>}  the stored venue, or a 409/422 response.
     */
    eventsVenueCreate: async (ctx, req) => answer(await create(ctx, "venue", req.body)),
    /**
     * Implements operation eventsVenueUpdate.
     *
     * Changes a venue, and with it every event held there.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id, req.body.
     * @returns {Promise<object>}  the stored venue, or a 404/409/422 response.
     */
    eventsVenueUpdate: async (ctx, req) => answer(await update(ctx, "venue", req.params.id, req.body)),
    /**
     * Implements operation eventsVenueDelete.
     *
     * Deletes a venue no event uses.
     *
     * @param {object} ctx
     * @param {object} req  req.params.id.
     * @returns {Promise<object>}  { deleted: true }, or a 404/409 response.
     */
    eventsVenueDelete: async (ctx, req) => remove(ctx, "venue", req.params.id),
    /**
     * Implements operation eventsScreen.
     *
     * The screen Configure opens: a form for one event or venue, and the events and venues the site has.
     *
     * @param {object} ctx
     * @param {object} req  req.query { edit, page, pageSize }: edit is "venue", "event:<uuid>" or "venue:<uuid>".
     * @returns {Promise<object>}  a screen document (schema/admin-screen.schema.json).
     */
    async eventsScreen(ctx, req) {
      const q = req.query || {};
      const draft = await draftOf(ctx);
      if (draft) return reviewScreen(ctx, draft, q);
      const zone = zoneOf(ctx);
      const venues = await venuesByName(ctx);
      const events = await views(ctx);
      const now = ctx.now();
      // what is coming first, then what is over, latest first
      const next = new Map(events.map((e) => [e.uuid, between([e], now)[0]]).filter(([, e]) => e));
      const listed = [...events.filter((e) => next.has(e.uuid)).sort((a, b) => byTime(next.get(a.uuid), next.get(b.uuid))), ...events.filter((e) => !next.has(e.uuid)).reverse()];
      const shownAt = (e) => next.get(e.uuid) || e;
      const row = rowOf(q.edit);
      const record = row ? (row.kind === "event" ? events : venues).find((x) => x.uuid === row.id) : null;
      const kind = record ? row.kind : text(q.edit) === "venue" ? "venue" : "event";
      const edit = record ? `${kind}:${record.uuid}` : kind === "venue" ? "venue" : "";
      const venueName = (v) => [v.name, v.room].filter(Boolean).join(", ");
      const choose = { property: "edit", title: "Working on", description: "Choose, then apply, to open another one", inputMethod: "select", options: Object.fromEntries([["", "A new event"], ["venue", "A new venue"], ...listed.map((e) => [`event:${e.uuid}`, `${e.title}, ${said(shownAt(e).start, e.timeZone)}`]), ...venues.map((v) => [`venue:${v.uuid}`, `Venue: ${venueName(v)}`])]) };
      const field = (property, title, description = "", options = null) => ({ property, title, ...(description ? { description } : {}), inputMethod: options ? "select" : "textfield", ...(options ? { options } : {}) });
      let fields;
      let values;
      if (kind === "venue") {
        const v = record || {};
        fields = [choose, field("name", "Name"), field("room", "Room, field or sheet"), field("address", "Address"), field("mapUrl", "Map link")];
        values = { edit, name: v.name || "", room: v.room || "", address: v.address || "", mapUrl: v.mapUrl || "" };
      } else {
        const e = record || { status: "scheduled", timeZone: zone };
        const how = ruleForm(e.repeats);
        fields = [
          choose, field("title", "Title"),
          field("start", "Start", "Such as 2027-01-15 18:00, or 2027-01-15 for all day"),
          field("end", "End", "The same way; empty when not known"),
          field("timeZone", "Time zone", "Such as America/New_York"),
          field("freq", "Repeats", "The start and end above are the first time", { "": "Does not repeat", DAILY: "Every day", WEEKLY: "Every week", MONTHLY: "Every month on the same date", MONTHLYDAY: "Every month on the same weekday, such as the second Tuesday", MONTHLYLAST: "Every month on the last such weekday", YEARLY: "Every year" }),
          { ...field("every", "Repeat every", "2 is every other day, week, month or year"), inputMethod: "number" },
          field("days", "Days of the week", "For every week, such as Mon, Wed; empty for the start's own day"),
          field("until", "Last date", "Such as 2027-05-01; empty when it goes on"),
          field("skip", "Not on", "Dates it does not happen, such as 2027-02-12, 2027-02-19; for one that moved, add an event of its own"),
          field("cancelledOn", "Cancelled on", "Dates people should see as cancelled"),
          field("venue", "Venue", "", Object.fromEntries([["", "None"], ...venues.map((v) => [v.uuid, venueName(v)])])),
          field("status", "Status", "", { scheduled: "Scheduled", tentative: "Tentative", cancelled: "Cancelled", postponed: "Postponed" }),
          field("group", "Group", "A team, section or track; each gets its own calendar"),
          field("category", "Category", "Such as Practice or Workshop"),
          field("page", "Page about it", "", Object.fromEntries([["", "None"], ...(await ctx.entities.list("page")).map((p) => [p.id, p.title || p.id])])),
          field("description", "Description"),
        ];
        values = { edit, title: e.title || "", start: said(e.start, e.timeZone), end: said(e.end, e.timeZone), timeZone: e.timeZone, ...how, skip: e.skip || "", cancelledOn: e.cancelledOn || "", venue: e.venue ? e.venue.uuid : "", status: e.status, group: e.group || "", category: e.category || "", page: e.page || "", description: e.description || "" };
      }
      const pageSize = Math.min(100, Math.max(1, Math.trunc(Number(q.pageSize)) || 25));
      const page = Math.min(Math.max(1, Math.ceil(listed.length / pageSize)), Math.max(1, Math.trunc(Number(q.page)) || 1));
      const uses = (v) => events.filter((e) => e.venue && e.venue.uuid === v.uuid).length;
      const rowAction = { label: "Edit", icon: "icons:create", param: "edit" };
      return {
        title: "Events",
        description: `New events are in ${zone} unless you say otherwise. People can subscribe to events.ics in their own calendar. An event that repeats is listed once, with its next time.`,
        query: { edit, page, pageSize },
        blocks: [
          { type: "filters", fields, values },
          { type: "actions", items: [{ id: "save", label: record ? `Save ${kind}` : `Add ${kind}`, icon: "icons:save", variant: "primary", operation: "eventsScreenSave", filters: true, body: { edit } }, { id: "import", label: "Import a schedule", icon: "icons:file-upload", operation: "eventsImport", file: { accept: [".csv", ".ics"], maxBytes: MAX_BYTES, tooBig: "That file is over 1 MB. Split it, or save only the schedule." } }] },
          {
            type: "table", caption: "Events", rowKey: "id", select: true, rowAction, empty: "No events yet.",
            columns: [{ key: "title", label: "Event" }, { key: "start", label: "Starts" }, { key: "end", label: "Ends" }, { key: "repeats", label: "Repeats" }, { key: "zone", label: "Time zone" }, { key: "venue", label: "Venue" }, { key: "group", label: "Group" }, { key: "status", label: "Status" }],
            rows: listed.slice((page - 1) * pageSize, page * pageSize).map((e) => ({ id: `event:${e.uuid}`, title: e.title, start: said(shownAt(e).start, e.timeZone), end: said(shownAt(e).end, e.timeZone), repeats: repeatWords(e), zone: e.timeZone, venue: e.venue ? venueName(e.venue) : "", group: e.group, status: next.has(e.uuid) ? shownAt(e).status : `${e.status}, over` })),
            paging: { page, pageSize, total: listed.length, pageSizes: [25, 50, 100] },
          },
          {
            type: "table", caption: "Venues", rowKey: "id", select: true, rowAction, empty: "No venues yet.",
            columns: [{ key: "name", label: "Venue" }, { key: "room", label: "Room" }, { key: "address", label: "Address" }, { key: "events", label: "Events", kind: "number" }],
            rows: venues.map((v) => ({ id: `venue:${v.uuid}`, name: v.name, room: v.room || "", address: v.address || "", events: uses(v) })),
          },
          { type: "actions", items: [
            { id: "cancel", label: "Cancel events", icon: "notification:event-busy", operation: "eventsScreenCancel", selection: "required", confirm: "Cancel what is checked? An event that repeats is cancelled on every date; for one date, edit it and use Cancelled on." },
            { id: "delete", label: "Delete", icon: "icons:delete", variant: "danger", operation: "eventsScreenDelete", selection: "required", confirm: "Delete what is checked? An event people may have in their calendars is better cancelled, so they see it is off." },
          ] },
        ],
      };
    },
    /**
     * Implements operation eventsScreenSave.
     *
     * Saves the screen's form: a new event or venue, or changes to the one that is open.
     *
     * @param {object} ctx
     * @param {object} req  req.body { edit: what the form was drawn for, filters: its values }.
     * @returns {Promise<object>}  { message }, or a 404/409/422 response.
     */
    async eventsScreenSave(ctx, req) {
      const b = req.body || {};
      const f = b.filters && typeof b.filters === "object" ? { ...b.filters } : {};
      // choosing another one does not load it until it is applied: these values are not that one's
      if (text(f.edit) !== text(b.edit)) return bad(409, "Apply your choice under Working on first, then save");
      const row = rowOf(b.edit);
      const kind = row ? row.kind : text(b.edit) === "venue" ? "venue" : "event";
      if (kind === "event" && f.freq !== undefined && f.freq !== null) {
        const zone = known(text(f.timeZone)) ? text(f.timeZone) : zoneOf(ctx);
        const how = formRule(f, zone);
        if (how.message) return bad(422, how.message);
        f.repeats = how.rule;
      }
      const r = row ? await update(ctx, kind, row.id, f) : await create(ctx, kind, f);
      if (r.body) return r;
      const stray = kind === "event" ? strayDates(r) : [];
      return { message: `${kind === "event" ? "Event" : "Venue"} ${row ? "saved" : "added"}${stray.length ? `. It does not happen on ${stray.slice(0, 5).join(", ")} anyway: check that date` : ""}` };
    },
    /**
     * Implements operation eventsImport.
     *
     * Takes a .csv or .ics file to be looked over. It waits in a private store: no event is made or changed.
     *
     * @param {object} ctx
     * @param {object} req  req.body.file { name, text }.
     * @returns {Promise<object>}  { message }, or a 422 response saying what is wrong with the file.
     */
    async eventsImport(ctx, req) {
      const file = req.body && req.body.file && typeof req.body.file === "object" ? req.body.file : {};
      const written = typeof file.text === "string" ? file.text : "";
      if (clean(written) === "") return bad(422, "Choose a .csv or .ics file with a schedule in it");
      if (written.startsWith("PK\u0003\u0004")) return bad(422, "That is an Excel file. In Excel, save it as CSV and choose that one");
      if (new TextEncoder().encode(written).length > MAX_BYTES * 1.5) return bad(422, "That file is too big; save only the schedule");
      const draft = { name: Array.from(text(file.name)).slice(0, 100).join(""), at: new Date(ctx.now()).toISOString(), text: written };
      const read = readRows(draft, { zone: zoneOf(ctx), dates: "", today: said(new Date(ctx.now()).toISOString(), zoneOf(ctx)).slice(0, 10) });
      if (read.message) return bad(422, read.message);
      if (read.rows.length > MAX_ROWS) return bad(422, `It has ${read.rows.length} events; import up to ${MAX_ROWS} at a time`);
      await ctx.storage.write("import", draft);
      return { message: `Read ${count(read.rows.length, "event")}. Look them over, then add them` };
    },
    /**
     * Implements operation eventsImportAccept.
     *
     * Adds what the review shows to the site: new venues, new events and changes to ones imported before.
     *
     * @param {object} ctx
     * @param {object} req  req.body { filters: the review form's values, ids: only these rows }.
     * @returns {Promise<object>}  { message }, or a 404/409/422 response.
     */
    async eventsImportAccept(ctx, req) {
      const draft = await draftOf(ctx);
      const b = req.body || {};
      if (!draft) return bad(404, "There is no import to add");
      // one change, however many events: what follows a saved event (a view's files, a commit) follows once
      return ctx.transaction.run(() => acceptImport(ctx, draft, b.filters && typeof b.filters === "object" ? b.filters : {}, Array.isArray(b.ids) ? b.ids : null), { bulk: true, origin: "eventsImport" });
    },
    /**
     * Implements operation eventsImportDiscard.
     *
     * Forgets the file that is waiting to be looked over.
     *
     * @param {object} ctx
     * @returns {Promise<object>}  { message }.
     */
    async eventsImportDiscard(ctx) {
      await ctx.storage.write("import", {});
      return { message: "The import was discarded" };
    },
    /**
     * Implements operation eventsScreenCancel.
     *
     * Marks the events checked on the screen as cancelled.
     *
     * @param {object} ctx
     * @param {object} req  req.body.ids: row ids.
     * @returns {Promise<object>}  { message }.
     */
    async eventsScreenCancel(ctx, req) {
      let n = 0;
      for (const { kind, id } of idsOf(req)) if (kind === "event" && !(await update(ctx, kind, id, { status: "cancelled" })).body) n++;
      return { message: `Cancelled ${n} ${n === 1 ? "event" : "events"}` };
    },
    /**
     * Implements operation eventsScreenDelete.
     *
     * Deletes the events and venues checked on the screen; a venue that events still use stays.
     *
     * @param {object} ctx
     * @param {object} req  req.body.ids: row ids.
     * @returns {Promise<object>}  { message }.
     */
    async eventsScreenDelete(ctx, req) {
      let n = 0;
      let kept = 0;
      // events first, so a venue checked with its last event can go
      for (const { kind, id } of idsOf(req).sort((a, b) => order(a.kind, b.kind))) {
        const r = await remove(ctx, kind, id);
        if (r.deleted) n++;
        else if (r.status === 409) kept++;
      }
      return { message: `Deleted ${n}${kept ? `. Kept ${kept} ${kept === 1 ? "venue" : "venues"} that events use` : ""}` };
    },
  },
};
async function venuesByName(ctx) {
  return (await ctx.entities.list("venue")).sort((a, b) => order(a.name.toLowerCase(), b.name.toLowerCase()) || order(a.room || "", b.room || "") || order(a.uuid, b.uuid));
}
/** A stored record has a status of its own ("scheduled"), so it is wrapped; a refusal goes out as it is. */
const answer = (r) => (r.body && typeof r.status === "number" ? r : { status: 200, body: r });

export default plugin;
