/**
 * Copyright 2026 The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 */
import { LOCALES } from "./words.js";

// The site's own copies of these modules, so the block shares one Lit and one design system with the page. A site has no
// import map for a plugin's file, so they are loaded from where the site loads its elements: its CDN setting
// (__appCDN, "./" for a site that carries its own build), or WCGlobalBasePath where a page sets that.
const MODULES = globalThis.WCGlobalBasePath || (globalThis.__appCDN ? `${globalThis.__appCDN}build/es6/node_modules/` : "/node_modules/");
const lib = (path) => import(new URL(MODULES + path, globalThis.document.baseURI).href);
const [{ LitElement, html, css, nothing }, { DDDSuper }, { DDDBlockStyles, renderDDDBlockHeader }, { DDDStatusTokens }, { DDDAccentStyles }, { I18NMixin }] = await Promise.all([
  lib("lit/index.js"),
  lib("@haxtheweb/d-d-d/d-d-d.js"),
  lib("@haxtheweb/d-d-d/lib/DDDBlock.js"),
  lib("@haxtheweb/d-d-d/lib/DDDStatusTokens.js"),
  lib("@haxtheweb/d-d-d/lib/DDDAccent.js"),
  lib("@haxtheweb/i18n-manager/lib/I18NMixin.js"),
  lib("@haxtheweb/simple-icon/lib/simple-icon-lite.js"),
  lib("@haxtheweb/simple-icon/lib/simple-icons.js"),
]);

const DAY = 86400000;
const LAYOUTS = ["upcoming", "agenda", "month", "event"];
const isDate = (s) => /^\d{4}-\d{2}-\d{2}$/.test(s);
const plus = (day, n) => new Date(Date.parse(`${day}T00:00:00Z`) + n * DAY).toISOString().slice(0, 10);
const NOON = (day) => new Date(`${day}T12:00:00Z`);

// one request for every block on the page; a failed one is asked again by the next block
let shared = null;
function siteEvents() {
  if (!shared) {
    // events.json is written by the Events plugin beside the site's own pages, on a live site and in a static copy alike
    shared = fetch(new URL("events.json", globalThis.document.baseURI).href, { cache: "no-cache" }).then((r) => {
      if (!r.ok) throw new Error(`events.json ${r.status}`);
      return r.json();
    });
    shared.catch(() => { shared = null; });
  }
  return shared;
}

/**
 * `event-schedule`
 * `This site's events as a list, an agenda, a month or one event.`
 *
 * Reads the site's events.json, so what it shows is never typed into the page.
 * Times are shown where the event happens (its own time zone), with the zone
 * named. Every value is text: nothing from an event is rendered as HTML.
 *
 * ```html
 * <event-schedule heading="U10 games" layout="month" group="U10 A"></event-schedule>
 * ```
 *
 * @element event-schedule
 */
export class EventSchedule extends DDDSuper(I18NMixin(LitElement)) {
  static get tag() {
    return "event-schedule";
  }

  constructor() {
    super();
    this.heading = "";
    this.layout = "upcoming";
    this.group = "";
    this.category = "";
    this.event = "";
    this.limit = 5;
    this.hideSubscribe = false;
    this.results = null;
    this._data = null;
    this._failed = false;
    this._month = "";
    this.t = {
      events: "Events",
      loading: "Loading events",
      failed: "Events could not be loaded.",
      tryAgain: "Try again",
      none: "Nothing is coming up.",
      noneInMonth: "No events this month.",
      noEvent: "This event is no longer listed.",
      allDay: "All day",
      cancelled: "Cancelled",
      tentative: "Tentative",
      postponed: "Postponed",
      map: "Map",
      mapOf: "Map of {venue}",
      details: "Details",
      detailsOf: "Details of {event}",
      subscribe: "Subscribe",
      subscribeTo: "Subscribe to this calendar in your calendar app",
      download: "Calendar file",
      downloadTitle: "Download this calendar as a file",
      previousMonth: "Previous month",
      nextMonth: "Next month",
      today: "Today",
      more: "{count} more later",
      then: "Then {dates}",
    };
    this.registerLocalization({ context: this, localesPath: new URL("./locales", import.meta.url).href, locales: LOCALES });
  }

  static get properties() {
    return {
      ...super.properties,
      heading: { type: String },
      /** upcoming, agenda, month or event */
      layout: { type: String, reflect: true },
      group: { type: String },
      category: { type: String },
      /** the uuid of the one event shown when layout is event; empty for the next one */
      event: { type: String },
      limit: { type: Number },
      hideSubscribe: { type: Boolean, reflect: true, attribute: "hide-subscribe" },
      /** what a view answers ({ view, fields, records }), drawn in place of the site's events: set by site-view */
      results: { type: Object, attribute: false },
      _data: { state: true },
      _failed: { state: true },
      /** the month shown, YYYY-MM */
      _month: { state: true },
    };
  }

  connectedCallback() {
    super.connectedCallback();
    this._load();
  }

  willUpdate(changed) {
    if (super.willUpdate) super.willUpdate(changed);
    if (changed.has("results") && this.results) {
      this._data = this._fromView(this.results);
      this._failed = false;
      this._month = this._nearestMonth();
    }
  }

  /**
   * A view's records as events: the first date is when each starts, and one called end is when it is over. A record that
   * is no event has no zone or status of its own, so its day is the reader's.
   */
  _fromView({ fields, records }) {
    const date = (fields.find((f) => f.type === "date") || {}).name;
    const link = (fields.find((f) => f.type === "link") || {}).name;
    const here = new Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC";
    const zone = (z) => { try { return z && new Intl.DateTimeFormat("en", { timeZone: z }) ? z : here; } catch { return here; } };
    const events = records.filter((r) => date && !Number.isNaN(Date.parse(r[date]))).map((r) => ({
      uuid: r.id, title: r.title, start: r[date], end: date !== "end" && !Number.isNaN(Date.parse(r.end)) ? r.end : "", allDay: isDate(r[date]), timeZone: zone(r.timeZone),
      status: ["cancelled", "tentative", "postponed"].includes(r.status) ? r.status : "scheduled", venue: typeof r.venue === "string" && r.venue ? { name: r.venue } : null, link: (link && r[link]) || "", group: "", category: "",
    }));
    return { timeZone: here, events, feeds: [] };
  }

  /** This month when a view has something in it, else the next month that does, else the last. */
  _nearestMonth() {
    const now = this._today.slice(0, 7);
    const months = this._events.map((e) => [e.first.slice(0, 7), e.last.slice(0, 7)]);
    if (!months.length || months.some(([from, to]) => from <= now && to >= now)) return now;
    const next = months.map(([from]) => from).filter((m) => m > now).sort()[0];
    return next || months.map(([, to]) => to).sort().pop();
  }

  async _load() {
    if (this.results) return;
    this._failed = false;
    try {
      this._data = await siteEvents();
    } catch {
      this._failed = true;
    }
  }

  get _lang() {
    return (this.closest("[lang]") || globalThis.document.documentElement).lang || undefined;
  }

  /** the day (YYYY-MM-DD) a moment falls on in a zone */
  _dayOf(iso, zone) {
    if (isDate(iso)) return iso;
    const p = Object.fromEntries(new Intl.DateTimeFormat("en-CA", { timeZone: zone, year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(new Date(iso)).map((x) => [x.type, x.value]));
    return `${p.year}-${p.month}-${p.day}`;
  }

  get _today() {
    return this._dayOf(new Date().toISOString(), (this._data && this._data.timeZone) || "UTC");
  }

  /** this block's events in time order, each time of one that repeats on its own, with the days it covers */
  get _events() {
    const all = (this._data && Array.isArray(this._data.events) ? this._data.events : []).filter((e) => (!this.group || e.group === this.group) && (!this.category || e.category === this.category));
    const each = all.flatMap((e) => (Array.isArray(e.times) ? e.times.map((t) => ({ ...e, ...t })) : [e]));
    const placed = each.map((e) => {
      const first = this._dayOf(e.start, e.timeZone);
      // an evening that ends at midnight is not on the next day too
      const end = e.end && !e.allDay ? new Date(Math.max(Date.parse(e.start), Date.parse(e.end) - 1)).toISOString() : e.end || e.start;
      return { ...e, first, last: this._dayOf(end, e.timeZone) };
    });
    // the first day of an event, then the hour; an all-day one leads its day
    const key = (e) => `${e.first} ${e.allDay ? "" : e.start}`;
    return placed.sort((a, b) => (key(a) < key(b) ? -1 : key(a) > key(b) ? 1 : 0));
  }

  _coming(events) {
    const now = Date.now();
    return events.filter((e) => (e.allDay ? e.last >= this._dayOf(new Date(now).toISOString(), e.timeZone) : Date.parse(e.end || e.start) >= now));
  }

  _format(day, options) {
    return new Intl.DateTimeFormat(this._lang, { ...options, timeZone: "UTC" }).format(NOON(day));
  }

  _time(iso, zone, named) {
    return new Intl.DateTimeFormat(this._lang, { hour: "numeric", minute: "2-digit", timeZone: zone, ...(named ? { timeZoneName: "short" } : {}) }).format(new Date(iso));
  }

  /** "6:00 PM – 7:30 PM EST", "All day", with the last day when it is another one */
  _when(e) {
    const last = e.last !== e.first ? this._format(e.last, { month: "short", day: "numeric" }) : "";
    if (e.allDay) return last ? `${this.t.allDay} – ${last}` : this.t.allDay;
    if (!e.end) return this._time(e.start, e.timeZone, true);
    return `${this._time(e.start, e.timeZone)} – ${last ? `${last}, ` : ""}${this._time(e.end, e.timeZone, true)}`;
  }

  static get styles() {
    return [
      ...(Array.isArray(super.styles) ? super.styles : [super.styles]),
      DDDStatusTokens,
      DDDAccentStyles,
      DDDBlockStyles,
      css`
        :host {
          display: block;
          margin-block: var(--ddd-spacing-4);
          --event-muted: light-dark(var(--ddd-theme-default-slateGray), var(--ddd-theme-default-limestoneLight));
          --event-line: light-dark(var(--ddd-theme-default-limestoneLight), var(--ddd-theme-default-slateGray));
        }
        :host([hidden]) {
          display: none !important;
        }
        .ddd-block {
          color: var(--ddd-status-default-ink);
          container-type: inline-size;
        }
        ul,
        dl,
        dd,
        p,
        h4 {
          margin: 0;
          padding: 0;
        }
        ul {
          list-style: none;
        }
        .item {
          display: grid;
          grid-template-columns: var(--ddd-spacing-14) minmax(0, 1fr);
          gap: var(--ddd-spacing-4);
          margin: 0;
          padding-block: var(--ddd-spacing-3);
          font-size: var(--ddd-font-size-4xs);
        }
        .item + .item,
        .day + .day {
          border-top: 1px solid var(--event-line);
        }
        .date {
          display: flex;
          flex-direction: column;
          align-items: center;
          line-height: var(--ddd-lh-120, 1.2);
          text-align: center;
        }
        .date .num {
          font-size: var(--ddd-font-size-s);
          font-weight: var(--ddd-font-weight-bold);
          font-variant-numeric: tabular-nums;
        }
        .date .mon,
        .date .dow,
        .muted {
          color: var(--event-muted);
          font-size: var(--ddd-font-size-4xs);
        }
        .name {
          font-size: var(--ddd-font-size-3xs);
          font-weight: var(--ddd-font-weight-bold);
          line-height: var(--ddd-lh-140, 1.4);
          overflow-wrap: anywhere;
        }
        .off .name {
          text-decoration: line-through;
        }
        .facts {
          display: flex;
          flex-wrap: wrap;
          gap: var(--ddd-spacing-1) var(--ddd-spacing-3);
          line-height: var(--ddd-lh-140, 1.4);
        }
        .desc {
          margin-top: var(--ddd-spacing-1);
          white-space: pre-line;
          overflow-wrap: anywhere;
        }
        .chip {
          display: inline-block;
          padding-inline: var(--ddd-spacing-2);
          border: 1px solid currentcolor;
          border-radius: var(--ddd-radius-sm);
          font-weight: var(--ddd-font-weight-bold);
        }
        .ddd-block-body {
          padding: var(--ddd-surface-padding, var(--ddd-spacing-4));
        }
        .ddd-block-body a {
          color: light-dark(var(--ddd-theme-default-link), var(--ddd-theme-default-linkLight));
          text-decoration: underline;
        }
        a:focus-visible,
        button:focus-visible {
          outline: var(--ddd-focus-ring, 2px solid currentcolor);
          outline-offset: 2px;
        }
        .day {
          padding-block: var(--ddd-spacing-3);
        }
        .day h4 {
          font-size: var(--ddd-font-size-3xs);
        }
        .day .item {
          display: block;
          padding-block: var(--ddd-spacing-2);
          border: 0;
        }
        .bar {
          display: flex;
          flex-wrap: wrap;
          align-items: center;
          justify-content: space-between;
          gap: var(--ddd-spacing-2);
          margin-bottom: var(--ddd-spacing-3);
        }
        .bar h4 {
          font-size: var(--ddd-font-size-xs);
        }
        .turn {
          display: flex;
          gap: var(--ddd-spacing-2);
        }
        .ddd-block-body button,
        .ddd-block-body .get a {
          box-sizing: border-box;
          display: inline-flex;
          align-items: center;
          gap: var(--ddd-spacing-1);
          min-height: var(--ddd-target-comfortable, 44px);
          padding-inline: var(--ddd-spacing-3);
          border: 1px solid var(--event-muted);
          border-radius: var(--ddd-radius-xs);
          background-color: transparent;
          color: var(--ddd-status-default-ink);
          font-family: var(--ddd-font-navigation);
          font-size: var(--ddd-font-size-4xs);
          text-decoration: none;
          cursor: pointer;
          --simple-icon-width: var(--ddd-icon-4xs);
          --simple-icon-height: var(--ddd-icon-4xs);
        }
        button:hover,
        .get a:hover {
          text-decoration: underline;
        }
        .get {
          display: flex;
          flex-wrap: wrap;
          gap: var(--ddd-spacing-2);
          margin-top: var(--ddd-spacing-3);
        }
        .ddd-block-body table,
        .ddd-block-body tr,
        .ddd-block-body thead,
        .ddd-block-body tbody {
          border: 0;
          background: none;
        }
        table {
          width: 100%;
          table-layout: fixed;
          border-collapse: collapse;
          font-size: var(--ddd-font-size-4xs);
        }
        .ddd-block-body th {
          border: 0;
          background: none;
          font-size: var(--ddd-font-size-4xs);
          padding: var(--ddd-spacing-1);
          color: var(--event-muted);
          font-weight: var(--ddd-font-weight-medium);
          text-align: start;
        }
        .ddd-block-body td {
          background: none;
          font-size: var(--ddd-font-size-4xs);
          height: var(--ddd-spacing-20);
          padding: var(--ddd-spacing-1);
          vertical-align: top;
          border: 1px solid var(--event-line);
        }
        td .n {
          display: inline-block;
          min-width: var(--ddd-spacing-6);
          text-align: center;
          font-variant-numeric: tabular-nums;
        }
        td.today .n {
          border-radius: var(--ddd-radius-sm);
          background-color: var(--ddd-status-default-ink);
          color: light-dark(var(--ddd-theme-default-white), var(--ddd-theme-default-coalyGray));
          font-weight: var(--ddd-font-weight-bold);
        }
        td.out {
          color: var(--event-muted);
        }
        td li {
          margin: 0;
          padding-block: 2px;
          font-size: var(--ddd-font-size-4xs);
          line-height: var(--ddd-lh-120, 1.2);
          overflow-wrap: anywhere;
        }
        td li.off {
          text-decoration: line-through;
        }
        .small {
          display: none;
        }
        /* seven columns need room: a narrow block lists the month's days */
        @container (max-width: 600px) {
          table {
            display: none;
          }
          .small {
            display: block;
          }
        }
        .sr-only {
          position: absolute;
          width: 1px;
          height: 1px;
          overflow: hidden;
          clip-path: inset(50%);
          white-space: nowrap;
        }
      `,
    ];
  }

  _status(e) {
    return ["cancelled", "tentative", "postponed"].includes(e.status) ? html`<span class="chip">${this.t[e.status]}</span>` : nothing;
  }

  _place(e) {
    if (!e.venue) return nothing;
    const name = [e.venue.name, e.venue.room].filter(Boolean).join(", ");
    const map = /^https?:\/\//i.test(e.venue.mapUrl || "") ? e.venue.mapUrl : "";
    return html`<span>${name}${e.venue.address && this.layout === "event" ? html`<br />${e.venue.address}` : nothing}</span>${
        map ? html`<a href="${map}" rel="noopener" aria-label="${this.t.mapOf.replace("{venue}", () => name)}">${this.t.map}</a>` : nothing
      }`;
  }

  _facts(e) {
    return html`<div class="facts">
      <span>${this._when(e)}</span>${this._place(e)}${this._status(e)}${
        e.link ? html`<a href="${new URL(e.link, globalThis.document.baseURI).href}" aria-label="${this.t.detailsOf.replace("{event}", () => e.title)}">${this.t.details}</a>` : nothing
      }
    </div>`;
  }

  _item(e, long) {
    return html`<li class="item ${e.status === "cancelled" ? "off" : ""}">
      <time class="date" datetime="${e.start}"
        ><span class="mon">${this._format(e.first, { month: "short" })}</span><span class="num">${this._format(e.first, { day: "numeric" })}</span
        ><span class="dow">${this._format(e.first, { weekday: "short" })}</span></time
      >
      <div>
        <div class="name">${e.title}</div>
        ${this._facts(e)}${long && e.description ? html`<p class="desc">${e.description}</p>` : nothing}
      </div>
    </li>`;
  }

  /** days with their events, for the agenda and a narrow month; a long event is on each day it covers */
  _days(events, from, to) {
    const days = new Map();
    for (const e of events) {
      for (let d = e.first < from ? from : e.first; d <= e.last && d <= to; d = plus(d, 1)) {
        if (!days.has(d)) days.set(d, []);
        days.get(d).push(e);
      }
    }
    return [...days].sort(([a], [b]) => (a < b ? -1 : 1));
  }

  _renderDays(days) {
    return days.map(
      ([day, list]) =>
        html`<div class="day">
          <h4>${this._format(day, { weekday: "long", month: "long", day: "numeric" })}</h4>
          <ul>
            ${list.map((e) => html`<li class="item ${e.status === "cancelled" ? "off" : ""}"><div class="name">${e.title}</div>${this._facts(e)}</li>`)}
          </ul>
        </div>`,
    );
  }

  _turn(by) {
    const [y, m] = this._shown.split("-").map(Number);
    this._month = new Date(Date.UTC(y, m - 1 + by, 1)).toISOString().slice(0, 7);
  }

  get _shown() {
    return this._month || this._today.slice(0, 7);
  }

  _renderMonth(events) {
    const month = this._shown;
    const first = `${month}-01`;
    const last = plus(plus(first, 31).slice(0, 7) === month ? plus(first, 32) : `${plus(first, 31).slice(0, 7)}-01`, -1);
    let firstDay = 7;
    try {
      const l = new Intl.Locale(this._lang || globalThis.navigator.language);
      firstDay = (l.getWeekInfo ? l.getWeekInfo() : l.weekInfo || {}).firstDay || 7;
    } catch {
      firstDay = 7;
    }
    const start = plus(first, -((NOON(first).getUTCDay() - (firstDay % 7) + 7) % 7));
    const days = new Map(this._days(events, start, plus(last, 6)));
    const weeks = [];
    for (let d = start; d <= last; d = plus(d, 7)) weeks.push(Array.from({ length: 7 }, (_, i) => plus(d, i)));
    const inMonth = [...days].filter(([d]) => d >= first && d <= last).sort(([a], [b]) => (a < b ? -1 : 1));
    const today = this._today;
    return html`<div class="bar">
        <h4 aria-live="polite">${this._format(first, { month: "long", year: "numeric" })}</h4>
        <div class="turn">
          <button type="button" aria-label="${this.t.previousMonth}" title="${this.t.previousMonth}" @click="${() => this._turn(-1)}"><simple-icon-lite icon="icons:chevron-left" aria-hidden="true"></simple-icon-lite></button>
          <button type="button" @click="${() => { this._month = this._today.slice(0, 7); }}"><simple-icon-lite icon="icons:today" aria-hidden="true"></simple-icon-lite>${this.t.today}</button>
          <button type="button" aria-label="${this.t.nextMonth}" title="${this.t.nextMonth}" @click="${() => this._turn(1)}"><simple-icon-lite icon="icons:chevron-right" aria-hidden="true"></simple-icon-lite></button>
        </div>
      </div>
      <table>
        <caption class="sr-only">${this._format(first, { month: "long", year: "numeric" })}</caption>
        <thead>
          <tr>${weeks[0].map((d) => html`<th scope="col" abbr="${this._format(d, { weekday: "long" })}">${this._format(d, { weekday: "short" })}</th>`)}</tr>
        </thead>
        <tbody>
          ${weeks.map(
            (week) =>
              html`<tr>
                ${week.map(
                  (d) =>
                    html`<td class="${d.startsWith(month) ? "" : "out"} ${d === today ? "today" : ""}" aria-current="${d === today ? "date" : nothing}">
                      <time class="n" datetime="${d}">${this._format(d, { day: "numeric" })}</time>
                      ${
                        days.has(d)
                          ? html`<ul>
                              ${days.get(d).map(
                                (e) =>
                                  html`<li class="${e.status === "cancelled" ? "off" : ""}">
                                    ${e.allDay || e.first !== d ? nothing : html`<span class="muted">${this._time(e.start, e.timeZone)}</span> `}${
                                      e.link ? html`<a href="${new URL(e.link, globalThis.document.baseURI).href}">${e.title}</a>` : e.title
                                    }${e.status !== "scheduled" ? html` <span class="muted">(${this.t[e.status]})</span>` : nothing}
                                  </li>`,
                              )}
                            </ul>`
                          : nothing
                      }
                    </td>`,
                )}
              </tr>`,
          )}
        </tbody>
      </table>
      <div class="small">${inMonth.length ? this._renderDays(inMonth) : html`<p>${this.t.noneInMonth}</p>`}</div>`;
  }

  /** the calendar people subscribe to: the group's or category's own when the block shows just that */
  get _feed() {
    const feeds = this._data && Array.isArray(this._data.feeds) ? this._data.feeds : [];
    const own = (this.group && !this.category && feeds.find((f) => f.kind === "group" && f.name === this.group)) || (this.category && !this.group && feeds.find((f) => f.kind === "category" && f.name === this.category));
    const file = (own || feeds.find((f) => f.kind === "all") || {}).file;
    return file && /^events[a-z0-9-]*\.ics$/.test(file) ? new URL(file, globalThis.document.baseURI).href : "";
  }

  _renderSubscribe() {
    const url = this.hideSubscribe || this.layout === "event" ? "" : this._feed;
    if (!url) return nothing;
    return html`<div class="get">
      <a href="${url.replace(/^https?:/, "webcal:")}" title="${this.t.subscribeTo}"><simple-icon-lite icon="notification:event-available" aria-hidden="true"></simple-icon-lite>${this.t.subscribe}</a>
      <a href="${url}" download title="${this.t.downloadTitle}"><simple-icon-lite icon="icons:file-download" aria-hidden="true"></simple-icon-lite>${this.t.download}</a>
    </div>`;
  }

  /** the next few dates after this one, for an event that repeats */
  _renderAfter(e, events) {
    const after = events.filter((x) => x.uuid === e.uuid && x.first > e.first && x.status !== "cancelled").slice(0, 3);
    if (!after.length) return nothing;
    const dates = after.map((x) => this._format(x.first, { month: "short", day: "numeric" }));
    return html`<p class="muted">${this.t.then.replace("{dates}", () => new Intl.ListFormat(this._lang, { type: "conjunction" }).format(dates))}</p>`;
  }

  _renderBody() {
    if (this._failed) {
      return html`<p role="alert">${this.t.failed}</p>
        <button type="button" @click="${this._load}"><simple-icon-lite icon="icons:refresh" aria-hidden="true"></simple-icon-lite>${this.t.tryAgain}</button>`;
    }
    if (!this._data) return html`<p>${this.t.loading}</p>`;
    const layout = LAYOUTS.includes(this.layout) ? this.layout : "upcoming";
    const events = this._events;
    if (layout === "month") return this._renderMonth(events);
    if (layout === "event") {
      const own = this.event ? events.filter((x) => x.uuid === this.event) : this._coming(events);
      // of one that repeats, the next time; when it is over, the last
      const e = this._coming(own)[0] || own[own.length - 1];
      return e ? html`<ul>${this._item(e, true)}</ul>${this._renderAfter(e, events)}` : html`<p>${this.event ? this.t.noEvent : this.t.none}</p>`;
    }
    // a view has chosen its records already, past ones too
    if (this.results) return events.length ? html`${this._renderDays(this._days(events, "0000-01-01", "9999-12-31"))}` : html`<p>${this.t.none}</p>`;
    const coming = this._coming(events);
    const limit = Math.max(1, Math.trunc(Number(this.limit)) || 5);
    const listed = coming.slice(0, limit);
    if (!listed.length) return html`<p>${this.t.none}</p>`;
    const more = coming.length - listed.length;
    return html`${layout === "agenda" ? this._renderDays(this._days(listed, this._today, "9999-12-31")) : html`<ul>${listed.map((e) => this._item(e))}</ul>`}${
      more > 0 ? html`<p class="muted">${this.t.more.replace("{count}", () => String(more))}</p>` : nothing
    }`;
  }

  render() {
    return html`<div class="ddd-block" role="group" aria-labelledby="hdr">
      ${renderDDDBlockHeader({ id: "hdr", icon: "icons:event", label: this.results ? this.results.view.title : [this.t.events, this.group, this.category].filter(Boolean).join(" · "), title: this.heading, titleTag: "h3" })}
      <div class="ddd-block-body">${this._renderBody()}${this._data ? this._renderSubscribe() : nothing}</div>
    </div>`;
  }

  /** Where the editor finds this block's settings labels in other languages. */
  static get haxPropertiesLocales() {
    return { localesPath: new URL("./locales", import.meta.url).href, locales: LOCALES };
  }

  static get haxProperties() {
    return new URL(`./${this.tag}.haxProperties.json`, import.meta.url).href;
  }
}

/** Ask for the events again, for a page that has just changed them (and tests). */
export const forgetEvents = () => { shared = null; };

globalThis.customElements.define(EventSchedule.tag, EventSchedule);
