/**
 * Copyright 2026 The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 */
import { LOCALES } from "./words.js";
import { solve } from "./check.js";
import { SILENT, walk } from "./logic.js";

// The site's own copies of these modules, so the block shares one Lit and one design system with the page (spec/07, Authoring).
const MODULES = globalThis.WCGlobalBasePath || (globalThis.__appCDN ? `${globalThis.__appCDN}build/es6/node_modules/` : "/node_modules/");
const lib = (path) => import(new URL(MODULES + path, globalThis.document.baseURI).href);
const [{ LitElement, html, css, nothing }, { repeat }, { DDDSuper }, { DDDBlockStyles, renderDDDBlockHeader }, { DDDStatusTokens }, { DDDAccentStyles }, { I18NMixin }, { siteApiFetch, getSiteApiJwt }] = await Promise.all([
  lib("lit/index.js"),
  lib("lit/directives/repeat.js"),
  lib("@haxtheweb/d-d-d/d-d-d.js"),
  lib("@haxtheweb/d-d-d/lib/DDDBlock.js"),
  lib("@haxtheweb/d-d-d/lib/DDDStatusTokens.js"),
  lib("@haxtheweb/d-d-d/lib/DDDAccent.js"),
  lib("@haxtheweb/i18n-manager/lib/I18NMixin.js"),
  // a request as the person signed in, for a private site; outside HAXcms, a plain one
  lib("@haxtheweb/haxcms-elements/lib/core/utils/site-api-auth-fetch.js").catch(() => ({ siteApiFetch: (...asking) => fetch(...asking), getSiteApiJwt: () => "" })),
]);
// for a plugin whose block extends this one
export { html, css, nothing, lib, siteApiFetch, getSiteApiJwt };
// each upgrades in place when it arrives
for (const path of ["simple-fields/lib/simple-fields-field.js", "simple-icon/lib/simple-icon-lite.js", "simple-icon/lib/simple-icons.js"]) {
  lib(`@haxtheweb/${path}`).catch((e) => console.warn(`forms-form: ${path} did not load`, e));
}

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
// what each type of question is on the page; what a browser helps to fill in
const INPUT = { text: "text", email: "email", textarea: "textarea", select: "select", radio: "radio", checkbox: "checkbox", checkboxes: "checkbox", number: "number", date: "date" };
const PROBLEMS = { required: "needed", invalid: "choose", long: "tooLong", email: "notEmail", date: "notDate", number: "notNumber" };

/**
 * `forms-form`
 * `A form made on the site's Forms screen, for people to fill in.`
 *
 * It asks the site for the form by its uuid, so one edit there changes every page that shows it. What is sent goes to the
 * site's own server and is read only by people who can edit the site. Every word of a form is text, never markup.
 *
 * A form that is gone, or whose plugin is off, shows visitors nothing; someone signed in is told why.
 *
 * ```html
 * <forms-form form="5c1f0a92-7d34-4b8e-a6c5-2e9b1d3f4a60"></forms-form>
 * ```
 *
 * A plugin whose records are forms of another kind extends it (quiz does): the statics say what differs.
 *
 * @fires forms-form-sent - it was received; the detail is the form's uuid, never an answer
 * @element forms-form
 */
export class FormsForm extends DDDSuper(I18NMixin(LitElement)) {
  static get tag() {
    return "forms-form";
  }

  /** Where its server answers, for one record. */
  static get route() {
    return "x/api/v1/plugins/forms/forms/";
  }

  /** The attribute that names the record. */
  static get source() {
    return "form";
  }

  /** The operation the editor lists them with. */
  static get lister() {
    return { plugin: "forms", operation: "formsList", key: "forms" };
  }

  /** For an element that extends this one: its own words in English, where they are translated, and which of them stand in for a word here. */
  static get words() {
    return {};
  }

  static get wordFiles() {
    return null;
  }

  static get instead() {
    return {};
  }

  constructor() {
    super();
    this.form = "";
    this.preview = null;
    this._form = null;
    this._values = {};
    this._problems = {};
    this._error = "";
    this._state = "loading";
    this._editing = false;
    this._work = null;
    this._page = 0;
    this.t = {
      form: "Form",
      loading: "Loading…",
      name: "Name",
      email: "Email",
      send: "Send",
      sending: "Sending…",
      thanks: "Thank you. We received your answers.",
      another: "Send another",
      starred: "Questions with * need an answer.",
      anonymous: "This form is anonymous. Your name is not kept.",
      sentAs: "Sent as {name}",
      signIn: "Sign in to use this form.",
      choose: "Choose one",
      closedNow: "This form is closed.",
      gone: "This form was deleted. Visitors see nothing here.",
      pick: "Choose a form in this block's settings.",
      checkAnswers: "Some answers need another look:",
      needed: "Required",
      tooLong: "Too long",
      notEmail: "Write an email address, like name@example.com.",
      notDate: "Choose a date.",
      notNumber: "Write a number.",
      lowest: "Lowest",
      highest: "Highest",
      failed: "This could not be sent. Your answers are still here; please try again.",
      leaveEmpty: "Leave this empty",
      noForm: "None",
      previous: "Previous",
      next: "Next",
      pageOf: "Page {page} of {pages}",
      ...this.constructor.words,
    };
    this.registerLocalization({ context: this, namespace: "forms", localesPath: new URL("./locales", import.meta.url).href, locales: LOCALES });
    if (this.constructor.wordFiles) this.registerLocalization({ context: this, ...this.constructor.wordFiles, keys: Object.keys(this.constructor.words) });
  }

  static get properties() {
    return {
      ...super.properties,
      /** the uuid of the form to show */
      form: { type: String },
      /** a form to draw instead of asking for one; it sends nothing (the Forms screen) */
      preview: { type: Object, attribute: false },
      _form: { state: true },
      _values: { state: true },
      _problems: { state: true },
      _error: { state: true },
      /** loading, ready, sending, sent, missing */
      _state: { state: true },
      _editing: { state: true },
      /** which page of the form is open, from 0 */
      _page: { state: true },
    };
  }

  disconnectedCallback() {
    this._drop();
    super.disconnectedCallback();
  }

  willUpdate(changed) {
    if (super.willUpdate) super.willUpdate(changed);
    if (changed.has("preview") && this.preview) {
      this._form = this.preview;
      this._state = "ready";
    } else if (changed.has(this.constructor.source) && !this.preview) {
      this._form = null;
      this._values = {};
      this._problems = {};
      this._error = "";
      this._page = 0;
      this._state = "loading";
      this._drop();
      this._load();
    }
  }

  /** A word, or the one that stands in for it. */
  _w(key) {
    return this.t[this.constructor.instead[key] || key];
  }

  // ---- the server ----
  /** The record in what the server answered. */
  _recordIn(said) {
    return said.form;
  }

  _url(what) {
    return new URL(`${this.constructor.route}${this._id}/${what}`, globalThis.document.baseURI).href;
  }

  get _id() {
    return String(this[this.constructor.source] || "").trim().toLowerCase();
  }

  async _load() {
    const id = this._id;
    let form = null;
    if (UUID.test(id)) {
      try {
        const answer = await siteApiFetch(this._url("show"), { headers: { Accept: "application/json" } });
        form = answer.ok ? this._recordIn(await answer.json()) : null;
      } catch {
        form = null;
      }
    }
    if (id !== this._id || this.preview) return;
    this._form = form;
    this._state = form ? "ready" : "missing";
  }

  /** Start on the quiet check, so it is usually done before anyone presses Send. */
  _prepare() {
    if (this._work && this._work.good > Date.now()) return this._work;
    this._drop();
    // a little short of what the server allows, so a check never runs out on its way there
    const work = { stopped: false, good: Date.now() + 60000 };
    work.done = (async () => {
      const answer = await siteApiFetch(this._url("check"), { headers: { Accept: "application/json" } });
      if (!answer.ok) throw new Error(String(answer.status));
      const { check, bits, lasts } = await answer.json();
      work.good = Date.now() + lasts - 60000;
      return solve(check, bits, work);
    })();
    // a failed one is asked for again when the form is sent
    work.done.catch(() => { if (this._work === work) this._work = null; });
    this._work = work;
    return work;
  }

  _drop() {
    if (this._work) this._work.stopped = true;
    this._work = null;
  }

  async _post(check) {
    const cms = globalThis.HAXCMS && globalThis.HAXCMS.requestAvailability ? globalThis.HAXCMS.requestAvailability() : null;
    const { name, email } = this._values;
    // what was typed into a question that is no longer shown stays here
    const values = Object.fromEntries(this._visible.filter((q) => !SILENT.includes(q.type) && this._values[q.name] !== undefined && !["name", "email"].includes(q.name)).map((q) => [q.name, this._values[q.name]]));
    const body = { values, check, website: this.renderRoot.querySelector("[name=website]").value, page: (cms && cms.store && cms.store.activeId) || "" };
    if (this._form.from === "contact") Object.assign(body, { name, email });
    const answer = await siteApiFetch(this._url("submissions"), { method: "POST", headers: { Accept: "application/json", "Content-Type": "application/json" }, body: JSON.stringify(body) });
    return { status: answer.status, said: await answer.json().catch(() => ({})) };
  }

  async _send(e) {
    e.preventDefault();
    if (this._editing || this._state !== "ready") return;
    if (this._at < this._pages.length - 1) return this._forward();
    if (this.preview) return;
    this._error = "";
    this._problems = this._look();
    if (Object.keys(this._problems).length) return this._toProblems();
    this._state = "sending";
    let result;
    try {
      result = await this._post(await this._prepare().done);
      // the check ran out or was used: people should not have to know
      if (result.said.again) {
        this._drop();
        result = await this._post(await this._prepare().done);
      }
    } catch {
      result = { status: 0, said: {} };
    }
    this._drop();
    if (!this.isConnected) return;
    if (result.status === 200) return this._received(result.said);
    this._state = "ready";
    if (result.said.problems) {
      this._problems = result.said.problems;
      return this._toProblems();
    }
    // 4xx answers say what to do in words made for people
    this._error = (result.said.code === "SIGN_IN_REQUIRED" && this._w("signIn")) || (result.status >= 400 && result.said.error) || this.t.failed;
    return this._focus(".problems");
  }

  _received() {
    this._state = "sent";
    this._page = 0;
    this._values = {};
    this.dispatchEvent(new CustomEvent("forms-form-sent", { bubbles: true, composed: true, detail: { form: this._id } }));
    return this._focus(".sent");
  }

  _again() {
    this._state = "ready";
    this._focus("form");
  }

  async _focus(selector) {
    await this.updateComplete;
    const el = this.renderRoot.querySelector(selector);
    if (el) el.focus();
  }

  // ---- the questions ----
  /** Every question, with the two a contact form starts with. */
  get _questions() {
    const own = (this._form && this._form.fields) || [];
    return this._form && this._form.from === "contact" ? [{ name: "name", type: "text", label: this.t.name, required: true, autocomplete: "name" }, { name: "email", type: "email", label: this.t.email, required: true, autocomplete: "email" }, ...own] : own;
  }

  // ---- pages, and what is shown on them ----
  /** What is shown with the answers so far, page breaks and calculations with it, and what each comes to. */
  get _walked() {
    return walk(this._questions, (q) => {
      const value = this._values[q.name];
      return q.type === "checkbox" ? value === true : Array.isArray(value) ? value : String(value ?? "").trim() || undefined;
    });
  }

  get _visible() {
    return this._walked.asked;
  }

  /** The entries shown, a page at a time. Each page after a break starts with it. */
  get _pages() {
    const pages = [[]];
    for (const q of this._visible) {
      if (q.type === "step" && pages[pages.length - 1].length) pages.push([]);
      pages[pages.length - 1].push(q);
    }
    return pages;
  }

  /** The page that is open: an earlier answer may have taken the last ones away. */
  get _at() {
    return Math.min(this._page, this._pages.length - 1);
  }

  /** On to the next page once this one is in order. The builder's preview lets anyone look around. */
  _forward() {
    this._error = "";
    this._problems = this.preview ? {} : this._look(this._pages[this._at]);
    if (Object.keys(this._problems).length) return this._toProblems();
    return this._turn(this._at + 1);
  }

  _turn(page) {
    this._page = page;
    this._error = "";
    this._problems = {};
    return this._focus(".page");
  }

  /** What can be told is wrong before asking the server, which has the last word. */
  _look(questions = this._visible) {
    const problems = {};
    for (const q of questions) {
      if (SILENT.includes(q.type)) continue;
      const value = this._values[q.name];
      const text = String(value ?? "").trim();
      if (q.type === "checkbox" ? q.required && value !== true : q.required && text === "") problems[q.name] = "required";
      else if (text === "") continue;
      else if (q.type === "email" && !/^[^\s@]+@[^\s@.]+(\.[^\s@.]+)+$/.test(text)) problems[q.name] = "email";
      else if (q.type === "number" && !Number.isFinite(Number(text))) problems[q.name] = "number";
      else if (q.type === "number" && ((q.min !== undefined && Number(text) < q.min) || (q.max !== undefined && Number(text) > q.max))) problems[q.name] = "range";
    }
    return problems;
  }

  _problem(q) {
    const what = this._problems[q.name];
    if (!what) return "";
    if (what === "range" && q.min === undefined) return `${this.t.notNumber} ${this.t.highest}: ${q.max}`;
    if (what === "range" && q.max === undefined) return `${this.t.notNumber} ${this.t.lowest}: ${q.min}`;
    if (what === "range") return `${this.t.notNumber} ${q.min}–${q.max}`;
    return this.t[PROBLEMS[what]] || this.t.choose;
  }

  _toProblems() {
    this._error = this.t.checkAnswers;
    const page = this._pages.findIndex((p) => p.some((q) => this._problems[q.name]));
    if (page >= 0) this._page = page;
    this._focus(".problems");
  }

  _empty(q) {
    return q.type === "checkbox" ? false : q.type === "checkboxes" ? [] : "";
  }

  _change(q, value) {
    const next = q.type === "checkbox" ? value === true : q.type === "checkboxes" ? (Array.isArray(value) ? value : []) : (value ?? "");
    if (JSON.stringify(this._values[q.name] ?? this._empty(q)) === JSON.stringify(next)) return;
    this._values = { ...this._values, [q.name]: next };
    if (this._problems[q.name]) {
      const { [q.name]: _gone, ...left } = this._problems;
      this._problems = left;
      if (!Object.keys(left).length && this._error === this.t.checkAnswers) this._error = "";
    }
    if (!this.preview && !this._editing) this._prepare();
  }

  async _goTo(e, q) {
    e.preventDefault();
    const page = this._pages.findIndex((p) => p.includes(q) || p.some((x) => x.name === q.name));
    if (page >= 0) this._page = page;
    await this.updateComplete;
    const field = this.renderRoot.querySelector(`#${q.name}`);
    if (!field) return;
    const input = field.shadowRoot && field.shadowRoot.querySelector("input, select, textarea");
    (input || field).focus();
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
          --form-muted: light-dark(var(--ddd-theme-default-slateGray), var(--ddd-theme-default-limestoneLight));
          --form-line: light-dark(var(--ddd-theme-default-slateGray), var(--ddd-theme-default-limestoneGray));
          --form-error: light-dark(var(--ddd-theme-default-error), var(--ddd-theme-default-errorLight));
          --form-accent: light-dark(var(--ddd-theme-default-link), var(--ddd-theme-default-linkLight));
        }
        :host([hidden]) {
          display: none !important;
        }
        .ddd-block {
          color: var(--ddd-status-default-ink);
        }
        .ddd-block-body {
          padding: var(--ddd-surface-padding, var(--ddd-spacing-4));
          font-size: var(--ddd-font-size-4xs);
        }
        .ddd-block-body p,
        ul {
          margin: 0 0 var(--ddd-spacing-4);
          padding: 0;
          font-size: var(--ddd-font-size-4xs);
          line-height: var(--ddd-lh-150, 1.5);
          overflow-wrap: anywhere;
        }
        .text {
          white-space: pre-line;
        }
        .muted {
          color: var(--form-muted);
        }
        form {
          display: grid;
          gap: var(--ddd-spacing-4);
          max-width: 640px;
        }
        form:focus,
        .problems:focus,
        .sent:focus {
          outline: none;
        }
        simple-fields-field {
          margin: 0;
          padding: 0;
          border: 0;
          --simple-fields-color: var(--ddd-status-default-ink);
          --simple-fields-field-color: var(--ddd-status-default-ink);
          --simple-fields-background-color: transparent;
          --simple-fields-accent-color: var(--form-accent);
          --simple-fields-error-color: var(--form-error);
          --simple-fields-font-family: var(--ddd-font-navigation);
          --simple-fields-detail-font-family: var(--ddd-font-navigation);
          --simple-fields-font-size: var(--ddd-font-size-4xs);
          --simple-fields-detail-font-size: var(--ddd-font-size-4xs);
          --simple-fields-line-height: 1.5;
          --simple-fields-detail-line-height: 1.5;
          --simple-fields-border-bottom-size: 0;
          --simple-fields-border-bottom-focus-size: 0;
          --simple-fields-margin: 0;
          --simple-fields-margin-small: var(--ddd-spacing-2);
          --simple-fields-input-max-width: 100%;
          --simple-fields-row-focus-outline-width: 0;
        }
        simple-fields-field::part(label),
        simple-fields-field::part(fieldset-legend) {
          font-family: var(--ddd-font-navigation);
          font-size: var(--ddd-font-size-4xs);
          font-weight: var(--ddd-font-weight-bold);
          line-height: 1.5;
        }
        /* a long question wraps inside its frame */
        simple-fields-field::part(fieldset-legend) {
          display: block;
          overflow-wrap: anywhere;
        }
        simple-fields-field::part(field-desc) {
          font-family: var(--ddd-font-navigation);
          font-size: var(--ddd-font-size-4xs);
          font-weight: var(--ddd-font-weight-regular);
          color: var(--form-muted);
          opacity: 1;
        }
        simple-fields-field[stacked]::part(field-main-inner) {
          box-sizing: border-box;
          min-height: var(--ddd-target-comfortable, 44px);
          margin-top: var(--ddd-spacing-1);
          padding: var(--ddd-spacing-2) var(--ddd-spacing-3);
          border: 1px solid var(--form-line);
          border-radius: var(--ddd-radius-sm);
        }
        simple-fields-field[stacked]:focus-within::part(field-main-inner) {
          outline: var(--ddd-border-size-md, 3px) solid var(--form-accent);
          outline-offset: 1px;
        }
        simple-fields-field[stacked][error]::part(field-main-inner) {
          border: 2px solid var(--form-error);
        }
        /* a box to tick, or a list to pick from: one frame around it, with room for a finger */
        simple-fields-field:not([stacked]) {
          padding: var(--ddd-spacing-2) var(--ddd-spacing-3);
          border: 1px solid var(--form-line);
          border-radius: var(--ddd-radius-sm);
        }
        simple-fields-field:not([stacked]):focus-within {
          outline: var(--ddd-border-size-md, 3px) solid var(--form-accent);
          outline-offset: 1px;
        }
        simple-fields-field:not([stacked])[error] {
          border: 2px solid var(--form-error);
        }
        simple-fields-field::part(option) {
          min-height: var(--ddd-target-comfortable, 44px);
          align-items: center;
        }
        simple-fields-field::part(option-label) {
          padding-inline-start: var(--ddd-spacing-2);
          font-size: var(--ddd-font-size-4xs);
        }
        .problems {
          padding: var(--ddd-spacing-3) var(--ddd-spacing-4);
          border: 2px solid var(--form-error);
          border-radius: var(--ddd-radius-sm);
        }
        .problems p,
        .problems ul {
          margin: 0;
        }
        .problems strong {
          color: var(--form-error);
        }
        .problems ul {
          padding-inline-start: var(--ddd-spacing-5);
        }
        .problems li {
          margin: 0;
          font-size: var(--ddd-font-size-4xs);
          line-height: 1.5;
        }
        .problems a {
          display: inline-block;
          padding-block: var(--ddd-spacing-1);
          color: var(--form-accent);
          text-decoration: underline;
        }
        a:focus-visible,
        button:focus-visible {
          outline: var(--ddd-border-size-md, 3px) solid var(--form-accent);
          outline-offset: 2px;
        }
        button {
          justify-self: start;
          display: inline-flex;
          align-items: center;
          gap: var(--ddd-spacing-2);
          min-height: var(--ddd-target-comfortable, 44px);
          padding: var(--ddd-spacing-2) var(--ddd-spacing-5);
          border: 2px solid var(--form-accent);
          border-radius: var(--ddd-radius-sm);
          background-color: var(--form-accent);
          color: light-dark(var(--ddd-theme-default-white), var(--ddd-theme-default-coalyGray));
          font-family: var(--ddd-font-navigation);
          font-size: var(--ddd-font-size-4xs);
          font-weight: var(--ddd-font-weight-bold);
          cursor: pointer;
          --simple-icon-width: var(--ddd-icon-4xs);
          --simple-icon-height: var(--ddd-icon-4xs);
        }
        button:hover {
          text-decoration: underline;
        }
        button.plain {
          background-color: transparent;
          color: var(--form-accent);
        }
        button[aria-disabled="true"] {
          cursor: progress;
        }
        .page {
          display: grid;
          gap: var(--ddd-spacing-4);
        }
        .page:focus {
          outline: none;
        }
        .page h4,
        .page p {
          margin: 0;
        }
        .page h4 {
          font-family: var(--ddd-font-navigation);
          font-size: var(--ddd-font-size-3xs);
          line-height: 1.3;
          overflow-wrap: anywhere;
        }
        .turn {
          display: flex;
          flex-wrap: wrap;
          gap: var(--ddd-spacing-3);
        }
        .sum {
          padding: var(--ddd-spacing-3) var(--ddd-spacing-4);
          border-inline-start: var(--ddd-border-size-md, 3px) solid var(--form-accent);
          font-family: var(--ddd-font-navigation);
          line-height: 1.5;
          overflow-wrap: anywhere;
        }
        .sum label {
          display: block;
          font-weight: var(--ddd-font-weight-bold);
        }
        .sum output {
          font-size: var(--ddd-font-size-3xs);
        }
        .trap {
          position: absolute;
          width: 1px;
          height: 1px;
          overflow: hidden;
          clip-path: inset(50%);
          white-space: nowrap;
        }
        .note {
          padding: var(--ddd-spacing-4);
          border: 1px dashed currentcolor;
          border-radius: var(--ddd-radius-sm);
          font-size: var(--ddd-font-size-4xs);
        }
      `,
    ];
  }

  /** What a calculation comes to, in the page's way of writing numbers; said aloud when it changes. */
  _renderSum(q) {
    const n = this._walked.values[q.name];
    const lang = this.lang || globalThis.document.documentElement.lang || undefined;
    return html`<div class="sum">
      <label for="${q.name}">${q.label}</label>
      <output id="${q.name}" aria-live="polite">${n === undefined ? "–" : new Intl.NumberFormat(lang, { minimumFractionDigits: Number.isInteger(n) ? 0 : q.decimals ?? 2, maximumFractionDigits: 6 }).format(n)}</output>
      ${q.help ? html`<p class="muted">${q.help}</p>` : nothing}
    </div>`;
  }

  _renderQuestion(q) {
    if (q.type === "calculation") return this._renderSum(q);
    const problem = this._problem(q);
    const options = q.options ? [...(q.type === "select" ? [{ value: "", text: this.t.choose }] : []), ...q.options.map((o) => (typeof o === "string" ? { value: o, text: o } : o))] : [];
    return html`<simple-fields-field
      id="${q.name}"
      type="${INPUT[q.type] || "text"}"
      label="${q.label}"
      .description="${q.help || ""}"
      .itemsList="${options}"
      .value="${this._values[q.name] ?? this._empty(q)}"
      ?stacked="${!["checkbox", "checkboxes", "radio"].includes(q.type)}"
      ?block-options="${["checkboxes", "radio"].includes(q.type)}"
      ?required="${q.required}"
      ?error="${problem !== ""}"
      .errorMessage="${problem}"
      min="${q.min ?? nothing}"
      max="${q.max ?? nothing}"
      autocomplete="${q.autocomplete || nothing}"
      @value-changed="${(e) => this._change(q, e.detail.value)}"
    ></simple-fields-field>`;
  }

  _renderProblems() {
    if (!this._error) return nothing;
    const wrong = this._visible.filter((q) => this._problems[q.name]);
    return html`<div class="problems" role="alert" tabindex="-1">
      <p><strong>${this._error}</strong></p>
      ${wrong.length ? html`<ul>${wrong.map((q) => html`<li><a href="#${q.name}" @click="${(e) => this._goTo(e, q)}">${q.label}</a>: ${this._problem(q)}</li>`)}</ul>` : nothing}
    </div>`;
  }

  _renderBody() {
    const form = this._form;
    if (this._state === "sent") {
      return html`<div class="sent" role="status" tabindex="-1"><p class="text">${form.confirmation || this.t.thanks}</p></div>
        <button type="button" class="plain" @click="${this._again}"><simple-icon-lite icon="icons:refresh" aria-hidden="true"></simple-icon-lite>${this.t.another}</button>`;
    }
    if (form.open === false && !this.preview) return html`<p>${this._w("closedNow")}</p>`;
    if (form.signIn) return html`<p>${this._w("signIn")}</p>`;
    // whose name goes with it is said before anything is sent; the builder's preview has nobody to name
    const sentAs = form.from === "signed-in" ? form.sentAs || (this.preview ? "abc123" : "") : "";
    const sending = this._state === "sending";
    const pages = this._pages;
    const at = this._at;
    const [first] = pages[at];
    const step = first && first.type === "step" ? first : null;
    const asked = step ? pages[at].slice(1) : pages[at];
    const last = at === pages.length - 1;
    const where = pages.length > 1 ? this.t.pageOf.replace("{page}", at + 1).replace("{pages}", pages.length) : "";
    return html`${form.description && at === 0 ? html`<p class="text">${form.description}</p>` : nothing}
      ${asked.some((q) => q.required) ? html`<p class="muted">${this.t.starred}</p>` : nothing}
      <form novalidate tabindex="-1" aria-labelledby="hdr" ?inert="${this._editing}" @submit="${this._send}">
        ${this._renderProblems()}
        <div class="page" tabindex="-1" role="${where || step ? "group" : nothing}" aria-label="${[step && step.label, where].filter(Boolean).join(", ") || nothing}">
          ${where || step ? html`<div>${step ? html`<h4>${step.label}</h4>` : nothing}${where ? html`<p class="muted">${where}</p>` : nothing}</div>` : nothing}
          ${step && step.help ? html`<p class="text">${step.help}</p>` : nothing}
          ${repeat(asked, (q) => q.name, (q) => this._renderQuestion(q))}
        </div>
        <div class="trap" aria-hidden="true"><label>${this.t.leaveEmpty}<input type="text" name="website" tabindex="-1" autocomplete="off" /></label></div>
        ${last && form.from === "anonymous" ? html`<p class="muted">${this.t.anonymous}</p>` : nothing}
        ${last && sentAs ? html`<p class="muted">${this.t.sentAs.replace("{name}", () => sentAs)}</p>` : nothing}
        <div class="turn">
          ${at > 0 ? html`<button type="button" class="plain" @click="${() => this._turn(at - 1)}"><simple-icon-lite icon="icons:arrow-back" aria-hidden="true"></simple-icon-lite>${this.t.previous}</button>` : nothing}
          ${last
            ? html`<button type="submit" aria-disabled="${sending ? "true" : nothing}"><simple-icon-lite icon="icons:send" aria-hidden="true"></simple-icon-lite>${sending ? this.t.sending : form.submitLabel || this.t.send}</button>`
            : html`<button type="submit" class="on"><simple-icon-lite icon="icons:arrow-forward" aria-hidden="true"></simple-icon-lite>${this.t.next}</button>`}
        </div>
      </form>`;
  }

  render() {
    if (this._state === "missing") {
      // only someone who can do something about it is told
      return getSiteApiJwt() ? html`<div class="note" role="note">${this._id ? this._w("gone") : this._w("pick")}</div>` : nothing;
    }
    if (this._state === "loading") return html`<p role="status">${this.t.loading}</p>`;
    return html`<div class="ddd-block" role="group" aria-labelledby="hdr">
      ${renderDDDBlockHeader({ id: "hdr", icon: "icons:assignment", label: this._w("form"), title: this._form.title, titleTag: "h3" })}
      <div class="ddd-block-body">${this._renderBody()}</div>
    </div>`;
  }

  // ---- in the editor ----
  haxHooks() {
    return { editModeChanged: "haxeditModeChanged", activeElementChanged: "haxactiveElementChanged", setupActiveElementForm: "haxsetupActiveElementForm" };
  }

  // someone editing the page picks the block up; they don't fill it in
  haxeditModeChanged(on) {
    this._editing = !!on;
  }

  haxactiveElementChanged(element, on) {
    if (on) this._editing = true;
  }

  /** Fill the Form setting with the site's forms, asked for each time the block is picked. */
  haxsetupActiveElementForm(props) {
    const field = props && props.settings && (props.settings.configure || []).find((f) => f.property === this.constructor.source);
    if (!field) return;
    const options = { "": this.t.noForm };
    for (const f of this.__forms || []) options[f.uuid] = f.title;
    // still loading, or gone: what is set stays set
    const set = this[this.constructor.source];
    if (set && !options[set]) options[set] = this._form ? this._form.title : set;
    field.options = options;
    if (!this.__forms) this._loadForms();
  }

  async _loadForms() {
    this.__forms = [];
    const { sitePluginsApi } = await lib("@haxtheweb/haxcms-elements/lib/core/utils/haxcms-site-plugins-api.js");
    const { plugin, operation, key } = this.constructor.lister;
    const answer = await sitePluginsApi().callPluginOperation(plugin, operation);
    this.__forms = answer && answer.status === 200 && Array.isArray(answer.data[key]) ? answer.data[key] : [];
    const hax = globalThis.HaxStore && globalThis.HaxStore.requestAvailability ? globalThis.HaxStore.requestAvailability() : null;
    if (this.__forms.length && hax && hax.activeNode === this) await hax.refreshActiveNodeForm();
    setTimeout(() => { this.__forms = null; }, 5000);
  }

  /** Where the editor finds this block's settings labels in other languages. */
  static get haxPropertiesLocales() {
    return { localesPath: new URL("./locales", import.meta.url).href, locales: LOCALES };
  }

  static get haxProperties() {
    return new URL(`./${this.tag}.haxProperties.json`, import.meta.url).href;
  }
}

// a plugin that extends it may have loaded this file by another address
if (!globalThis.customElements.get(FormsForm.tag)) globalThis.customElements.define(FormsForm.tag, FormsForm);
