// Reading a schedule someone made elsewhere (Node). Mirrored in src/php/EventsImport.php; both must read a file the same
// way. Nothing here stores anything: it turns the text of a .csv or .ics file into rows and says what is odd about each.
export const MAX_BYTES = 1000000;
export const MAX_ROWS = 500;

const MONTHS = ["january", "february", "march", "april", "may", "june", "july", "august", "september", "october", "november", "december"];
// the names a column goes by, written without spaces or capitals
const COLUMNS = {
  title: ["title", "event", "eventname", "eventtitle", "name", "summary", "subject", "activity", "game"],
  date: ["date", "startdate", "day", "when", "eventdate", "startson"],
  start: ["starttime", "time", "start", "begin", "begins", "from"],
  endDate: ["enddate", "endson"],
  end: ["endtime", "end", "ends", "finish", "to", "until"],
  venue: ["venue", "location", "place", "where", "facility", "site", "rink", "arena", "building", "venuename"],
  room: ["room", "field", "sheet", "court", "space"],
  address: ["address"],
  group: ["group", "team", "section", "track", "division", "class"],
  category: ["category", "type", "kind", "eventtype"],
  description: ["description", "notes", "details", "comments", "comment"],
  status: ["status"],
  id: ["id", "uid", "eventid"],
  zone: ["timezone", "tz", "zone"],
};
// what many places are called, so sharing one of these words says nothing
const GENERIC = ["arena", "building", "center", "centre", "church", "community", "complex", "court", "facility", "field", "fields", "gymnasium", "hall", "high", "house", "library", "park", "pavilion", "place", "recreation", "rink", "room", "school", "sheet", "sports", "stadium", "street", "theater", "theatre", "university"];
// zones as Outlook names them
const WINDOWS_ZONES = {
  "Eastern Standard Time": "America/New_York", "Central Standard Time": "America/Chicago", "Mountain Standard Time": "America/Denver", "US Mountain Standard Time": "America/Phoenix",
  "Pacific Standard Time": "America/Los_Angeles", "Alaskan Standard Time": "America/Anchorage", "Hawaiian Standard Time": "Pacific/Honolulu", "Atlantic Standard Time": "America/Halifax",
  "GMT Standard Time": "Europe/London", "W. Europe Standard Time": "Europe/Berlin", "Romance Standard Time": "Europe/Paris", "Central Europe Standard Time": "Europe/Budapest",
  "Central European Standard Time": "Europe/Warsaw", "FLE Standard Time": "Europe/Kiev", "India Standard Time": "Asia/Kolkata", "China Standard Time": "Asia/Shanghai",
  "Tokyo Standard Time": "Asia/Tokyo", "AUS Eastern Standard Time": "Australia/Sydney", "New Zealand Standard Time": "Pacific/Auckland",
};

export const clean = (v) => String(v ?? "").trim();
// a date, a time, a zone or a name is never longer: past this it is not looked into, so an odd file can't keep a server busy
const LONG = 100;
/** The same with every run of spaces as one plain space: spreadsheets put unbreakable ones in "6:00 PM". */
const flat = (v) => clean(v).replace(/[\p{Z}\s]+/gu, " ");
/** A name with only its letters and digits, for comparing. */
export const plain = (s) => clean(String(s).toLowerCase().replace(/[^\p{L}\p{N}]+/gu, " "));
/** The words that tell names apart on purpose: numbers and letters, as in "U12", "Team A" and "Rink 2". */
const marks = (s) => s.split(" ").filter((w) => /[0-9]/.test(w) || Array.from(w).length < 3).join(" ");
/** How many letters have to change to make one name the other. */
function distance(a, b) {
  const x = Array.from(a);
  const y = Array.from(b);
  let row = y.map((_, i) => i + 1);
  row.unshift(0);
  x.forEach((cx, i) => {
    const next = [i + 1];
    y.forEach((cy, j) => next.push(Math.min(next[j] + 1, row[j + 1] + 1, row[j] + (cx === cy ? 0 : 1))));
    row = next;
  });
  return row[y.length];
}
/** Whether one name looks like a slip for the other. Names marked apart ("U12" and "U14", "Team A" and "Team B") are never one. */
export function typo(a, b) {
  const x = plain(a);
  const y = plain(b);
  const n = Math.min(Array.from(x).length, Array.from(y).length);
  if (Math.max(x.length, y.length) > LONG) return false;
  return x !== y && marks(x) === marks(y) && n >= 4 && distance(x, y) <= (n >= 8 ? 2 : 1);
}
/** Whether two places may be one: a slip, or they share a word that is not just what such places are called. */
export function alike(a, b) {
  const x = plain(a);
  const y = plain(b);
  if (x === y || (marks(x) && marks(y) && marks(x) !== marks(y))) return false;
  const words = x.split(" ").filter((w) => Array.from(w).length >= 4 && !GENERIC.includes(w));
  return typo(a, b) || y.split(" ").some((w) => words.includes(w));
}
export const placeholder = (title) => /^\?+$/.test(title) || /(^|[^\p{L}\p{N}])(tbd|tba|tbc|hold|placeholder)($|[^\p{L}\p{N}])/iu.test(title);
const cutOff = (title) => /(…|\.\.\.|[-,:(/&])$/u.test(title) || title.split("(").length > title.split(")").length;

// ---- CSV ----
/** The rows of a CSV, each { n: its row in the sheet, cells }. Commas, semicolons and tabs are all in use. */
export function csvRows(source) {
  const s = source.replace(/^\uFEFF/, "");
  const count = { ",": 0, ";": 0, "\t": 0 };
  let quoted = false;
  for (const c of s) {
    if (c === '"') quoted = !quoted;
    else if (!quoted && (c === "\n" || c === "\r") && count[","] + count[";"] + count["\t"] > 0) break;
    else if (!quoted && count[c] !== undefined) count[c]++;
  }
  const mark = [",", ";", "\t"].reduce((best, c) => (count[c] > count[best] ? c : best));
  const rows = [];
  let cells = [];
  let cell = "";
  let n = 1;
  quoted = false;
  const endRow = () => {
    cells.push(clean(cell));
    if (cells.some((x) => x !== "")) rows.push({ n, cells });
    cells = [];
    cell = "";
    n++;
  };
  for (let i = 0; i < s.length; i++) {
    const c = s[i];
    if (quoted) {
      if (c !== '"') cell += c;
      else if (s[i + 1] === '"') { cell += '"'; i++; } else quoted = false;
    } else if (c === '"' && clean(cell) === "") { quoted = true; cell = ""; } else if (c === mark) { cells.push(clean(cell)); cell = ""; } else if (c === "\n" || c === "\r") {
      if (c === "\r" && s[i + 1] === "\n") i++;
      endRow();
    } else cell += c;
  }
  endRow();
  return rows;
}
/** The row that names the columns, among the first ten, and where each one is; null when there is none. */
export function columnsOf(rows) {
  for (let r = 0; r < Math.min(10, rows.length); r++) {
    const at = {};
    rows[r].cells.forEach((cell, i) => {
      const name = plain(cell).replace(/ /g, "");
      for (const [key, names] of Object.entries(COLUMNS)) if (at[key] === undefined && names.includes(name)) { at[key] = i; break; }
    });
    if (at.title !== undefined && (at.date !== undefined || at.start !== undefined)) return { row: r, at };
  }
  return null;
}
const two = (n) => String(n).padStart(2, "0");
const month = (word) => { const w = word.toLowerCase(); return w.length < 3 ? 0 : MONTHS.findIndex((m) => m.startsWith(w) || (w === "sept" && m === "september")) + 1; };
/**
 * A date at the start of what was written: { date, rest, noYear }, or null. A date like 3/4/2027 is read by dates, "mdy"
 * or "dmy". Without a year it is the next such day.
 */
export function dateIn(written, dates, today, isDate) {
  if (written.length > LONG) return null;
  const s = flat(written).replace(/^(mon|tue|wed|thu|fri|sat|sun)[a-z]*\.?,?\s+/i, "");
  let y = "";
  let m;
  let d;
  let hit;
  if ((hit = /^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})(?!\d)/.exec(s))) [, y, m, d] = hit;
  else if ((hit = /^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4}|\d{2})(?!\d)/.exec(s))) [, m, d, y] = hit;
  else if ((hit = /^(\d{1,2})\/(\d{1,2})(?![\d/])/.exec(s))) [, m, d] = hit;
  if (hit) { if (hit[1].length < 4 && dates === "dmy") [m, d] = [d, m]; } else if ((hit = /^([a-z]{3,9})\.?\s+(\d{1,2})(?:st|nd|rd|th)?(?!\d)(?:,?\s+(\d{4})(?!\d))?/i.exec(s)) && month(hit[1])) { m = month(hit[1]); d = hit[2]; y = hit[3] || ""; } else if ((hit = /^(\d{1,2})(?:st|nd|rd|th)?[\s-]+([a-z]{3,9})\.?(?:,?[\s-]+(\d{4}|\d{2})(?![\d:]))?/i.exec(s)) && month(hit[2])) { d = hit[1]; m = month(hit[2]); y = hit[3] || ""; } else return null;
  const rest = clean(s.slice(hit[0].length).replace(/^(\s*(,|@|-|T(?=\d)|at\s))+/i, ""));
  const make = (year) => `${year}-${two(Number(m))}-${two(Number(d))}`;
  if (y) { const date = make(y.length === 2 ? `20${y}` : y); return isDate(date) ? { date, rest, noYear: false } : null; }
  const year = Number(today.slice(0, 4));
  // the 29th of February may be some years off
  for (let i = 0; i < 9; i++) { const date = make(year + i); if (isDate(date) && date >= today) return { date, rest, noYear: true }; }
  return null;
}
/** Which way round a file writes 3/4/2027: "mdy", "dmy", or "" when nothing in it says. Null when it has no such dates. */
export function datesIn(cells) {
  let first = false;
  let second = false;
  let any = false;
  for (const c of cells.filter((x) => x.length <= LONG)) {
    const hit = /^(?:[a-z]{3,9}\.?,?\s+)?(\d{1,2})[-/.](\d{1,2})(?:[-/.](?:\d{4}|\d{2}))?(?!\d)/i.exec(flat(c));
    if (!hit) continue;
    any = true;
    if (Number(hit[1]) > 12) first = true;
    if (Number(hit[2]) > 12) second = true;
  }
  return !any ? null : first === second ? "" : first ? "dmy" : "mdy";
}
/** A time or a span of time: { start, end, unsure }, { open: true } for one not known yet, null for nothing, false when it can't be read. */
export function timeIn(written) {
  if (written.length > LONG) return false;
  const s = flat(written).toLowerCase().replace(/\./g, "");
  if (s === "" || s === "all day" || s === "allday") return null;
  if (/^(tbd|tba|tbc|\?+)$/.test(s)) return { open: true };
  const both = s.split(/\s*(?:-|–|—|\bto\b)\s*/u);
  if (both.length > 2) return false;
  const read = both.map((x) => {
    if (x === "noon") return { h: 12, m: 0, half: "set", short: false };
    if (x === "midnight") return { h: 0, m: 0, half: "set", short: false };
    const hit = /^(\d{1,2})(?::?(\d{2}))?(?::\d{2})?\s*([ap])?m?$/.exec(x);
    if (!hit) return null;
    const h = Number(hit[1]);
    const m = Number(hit[2] || 0);
    if (m > 59 || h > 23 || (hit[3] && (h < 1 || h > 12)) || (!hit[2] && !hit[3] && both.length === 1)) return null;
    return { h, m, half: hit[3] || "", short: h > 0 && h < 7 && hit[1].length === 1 };
  });
  if (read.includes(null)) return false;
  const at = (t, half) => (half === "p" || half === "a" ? (t.h % 12) + (half === "p" ? 12 : 0) : t.h) * 60 + t.m;
  const [a, b] = read;
  let start = at(a, a.half);
  let unsure = a.short && !a.half;
  if (b) {
    const end = at(b, b.half);
    // "6-7:30 pm" is one half of the day for both, "11-1 pm" is not
    if (!a.half && (b.half === "a" || b.half === "p") && a.h >= 1 && a.h <= 12) { start = at(a, b.half); if (start > end) start = at(a, b.half === "p" ? "a" : "p"); unsure = false; }
    return { start: `${two(Math.floor(start / 60))}:${two(start % 60)}`, end: `${two(Math.floor(end / 60))}:${two(end % 60)}`, unsure };
  }
  return { start: `${two(Math.floor(start / 60))}:${two(start % 60)}`, end: "", unsure };
}
const statusIn = (s) => { const x = s.toLowerCase(); return /cancel/.test(x) ? "cancelled" : /postpone/.test(x) ? "postponed" : /tentative|tbd|tba|tbc|hold|unconfirmed/.test(x) ? "tentative" : x === "" ? "" : "scheduled"; };
const empty = (n) => ({ n, id: "", title: "", start: "", end: "", zone: "", status: "", venue: "", room: "", address: "", group: "", category: "", description: "", repeats: "", skip: "", cancelledOn: "", flags: [], error: "" });

/** The events in a CSV. h: { isDate, known, nextDay }; how: { dates, zone, today }. */
export function fromCsv(rows, found, how, h) {
  const { at } = found;
  return rows.slice(found.row + 1).map(({ n, cells }) => {
    const cell = (key) => (at[key] === undefined ? "" : cells[at[key]] || "");
    const e = { ...empty(n), title: cell("title"), id: cell("id"), venue: cell("venue"), room: cell("room"), address: cell("address"), group: cell("group"), category: cell("category"), description: cell("description"), status: statusIn(cell("status")), zone: how.zone };
    const zone = cell("zone");
    if (zone) { if (h.known(zone)) e.zone = zone; else e.flags.push(`Time zone "${Array.from(zone).slice(0, 40).join("")}" is not known; taken as ${how.zone}`); }
    const written = cell("date") || cell("start");
    const day = dateIn(written, how.dates, how.today, h.isDate);
    if (!day) { e.error = written ? `Can't read the date "${Array.from(written).slice(0, 40).join("")}"` : "It has no date"; return e; }
    if (day.noYear) e.flags.push(`No year; taken as ${day.date.slice(0, 4)}`);
    const timeText = (at.date !== undefined && cell("date") ? cell("start") : "") || day.rest;
    const exact = /^\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/.exec(timeText);
    const time = exact ? null : timeIn(timeText);
    if (time === false) { e.error = `Can't read the time "${Array.from(timeText).slice(0, 40).join("")}"`; return e; }
    if (time && time.open) { e.flags.push("Its time is not known yet; added as tentative, all day"); e.status = e.status || "tentative"; }
    if (time && time.unsure) e.flags.push(`Morning or evening? Taken as ${time.start}`);
    const timed = exact || (time && time.start);
    e.start = exact ? `${day.date}T${timeText}` : timed ? `${day.date} ${time.start}` : day.date;
    // an end may be a date, a time or both
    const endCell = cell("end");
    const endsOn = dateIn(cell("endDate") || endCell, how.dates, day.date, h.isDate);
    const endText = endsOn && !cell("endDate") ? endsOn.rest : endCell || (endsOn ? endsOn.rest : "");
    const endExact = /^\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/.exec(endText);
    const endTime = endExact ? null : timeIn(endText);
    if (endTime === false) e.flags.push(`Can't read its end "${Array.from(endText).slice(0, 40).join("")}"; left empty`);
    const ends = endTime && endTime.start ? endTime.start : timed && !exact && time.end ? time.end : "";
    if (timed && endExact) e.end = `${endsOn ? endsOn.date : day.date}T${endText}`;
    else if (timed && ends) {
      const last = endsOn ? endsOn.date : day.date;
      // it goes past midnight
      e.end = `${!endsOn && !exact && ends < time.start ? h.nextDay(last) : last} ${ends}`;
    } else if (!timed && endsOn && endsOn.date !== day.date) e.end = endsOn.date;
    return e;
  });
}

// ---- iCalendar (RFC 5545) ----
/** One line as { name, params, value }; a colon or semicolon inside quotes is part of what is quoted. */
function property(line) {
  const pieces = [];
  let quoted = false;
  let from = 0;
  for (let i = 0; i < line.length; i++) {
    const c = line[i];
    if (c === '"') quoted = !quoted;
    else if (!quoted && (c === ";" || c === ":")) {
      pieces.push(line.slice(from, i));
      from = i + 1;
      if (c === ":") {
        const params = {};
        for (const x of pieces.slice(1)) { const eq = x.indexOf("="); if (eq > 0) params[x.slice(0, eq).toUpperCase()] = x.slice(eq + 1).replace(/"/g, ""); }
        return { name: pieces[0].toUpperCase(), params, value: line.slice(from) };
      }
    }
  }
  return null;
}
const unescaped = (s) => clean(s.replace(/\\(.)/gs, (_, c) => (c === "n" || c === "N" ? "\n" : c)));
const zoneIn = (name, known) => {
  if (!name || name.length > LONG) return "";
  if (known(name)) return name;
  if (WINDOWS_ZONES[name]) return WINDOWS_ZONES[name];
  // some programs put their own path in front: /example.org/20260101/America/New_York
  const tail = /[A-Za-z_]+\/[A-Za-z_]+(?:\/[A-Za-z_]+)?$/.exec(name);
  return tail && known(tail[0]) ? tail[0] : "";
};
/** An iCalendar time as it is written here: a date, or a date and time with a Z when it is in UTC. */
function icsWhen(value) {
  const hit = /^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})?(Z)?)?$/.exec(clean(value));
  return !hit ? "" : `${hit[1]}-${hit[2]}-${hit[3]}${hit[4] ? ` ${hit[4]}:${hit[5]}:${hit[6] || "00"}${hit[7] || ""}` : ""}`;
}
/** The events in a calendar file. h: { isDate, known, when, said, ruleOf, nextDay, dayBefore, later }; how: { zone }. */
export function fromIcs(source, how, h) {
  const lines = source.replace(/^\uFEFF/, "").replace(/\r\n|\r/g, "\n").replace(/\n[ \t]/g, "").split("\n");
  const events = [];
  let own = "";
  let open = null;
  let inside = 0;
  for (const line of lines) {
    const p = property(line);
    if (!p) continue;
    if (p.name === "BEGIN") { if (open) inside++; else if (p.value.toUpperCase() === "VEVENT") open = {}; } else if (p.name === "END") {
      if (open && inside) inside--;
      else if (open) { events.push(open); open = null; }
    } else if (!open && p.name === "X-WR-TIMEZONE") own = zoneIn(clean(p.value), h.known);
    else if (open && !inside) { if (p.name === "EXDATE") open.EXDATE = [...(open.EXDATE || []), p]; else if (!open[p.name]) open[p.name] = p; }
  }
  const rows = [];
  const changed = new Map();
  events.forEach((v, i) => {
    const value = (k) => (v[k] ? unescaped(v[k].value) : "");
    const e = { ...empty(i + 1), title: value("SUMMARY"), id: value("UID"), venue: value("LOCATION").replace(/\n+/g, ", "), description: value("DESCRIPTION"), category: v.CATEGORIES ? unescaped(v.CATEGORIES.value.split(/(?<!\\),/)[0]) : "" };
    const said = v.STATUS ? v.STATUS.value.toUpperCase() : "";
    e.status = { CANCELLED: "cancelled", TENTATIVE: "tentative", CONFIRMED: "scheduled" }[clean(said)] || "";
    const named = v.DTSTART ? v.DTSTART.params.TZID || "" : "";
    const zone = zoneIn(named, h.known);
    e.zone = zone || own || how.zone;
    if (named && !zone) e.flags.push(`Time zone "${Array.from(named).slice(0, 40).join("")}" is not known; taken as ${e.zone}`);
    const start = v.DTSTART ? h.when(icsWhen(v.DTSTART.value), e.zone) : null;
    if (!start) { e.error = "It has no date that can be read"; rows.push(e); return; }
    e.start = start;
    if (v.DTEND) {
      const end = h.when(icsWhen(v.DTEND.value), zoneIn(v.DTEND.params.TZID || "", h.known) || e.zone);
      // the last day of an all-day event is the one before its end
      if (end) e.end = h.isDate(end) ? (h.dayBefore(end) > start ? h.dayBefore(end) : "") : end;
    } else if (v.DURATION) {
      const d = /^\+?P(?:(\d{1,3})W)?(?:(\d{1,4})D)?(?:T(?:(\d{1,4})H)?(?:(\d{1,5})M)?(?:(\d{1,6})S)?)?$/.exec(clean(v.DURATION.value).toUpperCase());
      const days = d ? Number(d[1] || 0) * 7 + Number(d[2] || 0) : 0;
      const seconds = d ? days * 86400 + Number(d[3] || 0) * 3600 + Number(d[4] || 0) * 60 + Number(d[5] || 0) : 0;
      if (h.isDate(start)) { if (days > 1) e.end = h.later(start, (days - 1) * 86400); } else if (seconds) e.end = h.later(start, seconds);
    }
    if (v.RRULE) {
      const rule = h.ruleOf(v.RRULE.value, start, e.zone);
      if (rule.message) e.flags.push(`It repeats in a way that can't be kept, so only the first is added. ${rule.message}`);
      else e.repeats = rule.rule;
    }
    const dayOf = (p) => { const t = h.when(icsWhen(p), e.zone); return t ? h.said(t, e.zone).slice(0, 10) : ""; };
    if (e.repeats) e.skip = (v.EXDATE || []).flatMap((x) => x.value.split(",")).map(dayOf).filter(Boolean).join(" ");
    if (v["RECURRENCE-ID"]) {
      // one date of an event that repeats, changed: that date is left out of the whole, and stands by itself
      const day = dayOf(v["RECURRENCE-ID"].value);
      if (!changed.has(e.id)) changed.set(e.id, { skip: [], off: [] });
      const whole = changed.get(e.id);
      if (day) (e.status === "cancelled" ? whole.off : whole.skip).push(day);
      if (day && e.status === "cancelled") return;
      e.id = `${e.id}/${day}`;
      e.repeats = "";
      e.skip = "";
    }
    rows.push(e);
  });
  for (const e of rows) {
    const c = changed.get(e.id);
    if (!c || !e.repeats) continue;
    e.skip = clean(`${e.skip} ${c.skip.join(" ")}`);
    e.cancelledOn = c.off.join(" ");
  }
  return rows;
}
/** What a person should look at, whatever the file: names that were cut, and events that are only being held. */
export function look(e) {
  if (!e.error && e.title === "") e.error = "It has no title";
  if (e.error) return e;
  if (placeholder(e.title)) { e.flags.push("A placeholder; added as tentative"); e.status = e.status === "cancelled" ? e.status : "tentative"; } else if (cutOff(e.title)) e.flags.push("Its title may be cut off");
  return e;
}
