/**
 * Copyright 2026 The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 */
import { LOCALES, fill } from "./words.js";
import { COUNTED, SILENT, TESTS } from "./logic.js";

// for a plugin whose screen extends this one
export { fill };

// The site's own copies of these modules (spec/07, Authoring): one Lit and the admin's own styles. The preview is the block
// itself, so it looks as it will on a page.
const MODULES = globalThis.WCGlobalBasePath || (globalThis.__appCDN ? `${globalThis.__appCDN}build/es6/node_modules/` : "/node_modules/");
const lib = (path) => import(new URL(MODULES + path, globalThis.document.baseURI).href);
const [{ LitElement, html, css, nothing }, { HaxUiAdminStyles, HaxUiAdminIcons }, { I18NMixin }] = await Promise.all([
  lib("lit/index.js"),
  lib("@haxtheweb/d-d-d/lib/HaxUiAdminStyles.js"),
  lib("@haxtheweb/i18n-manager/lib/I18NMixin.js"),
]);
export { html, css, nothing, HaxUiAdminIcons };
// what the screen is built from: each upgrades in place when it arrives, so the list is there without waiting for them
for (const path of ["simple-icon/lib/simple-icon-lite.js", "hax-iconset/lib/simple-hax-iconset.js", "simple-fields/lib/simple-fields-field.js"]) {
  lib(`@haxtheweb/${path}`).catch((e) => console.warn(`forms-builder: ${path} did not load`, e));
}
import("./forms-form.js").catch((e) => console.warn("forms-builder: the preview did not load", e));

const TYPE_WORDS = { text: "typeText", textarea: "typeTextarea", email: "typeEmail", number: "typeNumber", date: "typeDate", select: "typeSelect", radio: "typeRadio", checkbox: "typeCheckbox", calculation: "typeCalculation", step: "typeStep" };
const TEST_WORDS = { is: "testIs", not: "testNot", above: "testAbove", below: "testBelow", filled: "testFilled", empty: "testEmpty" };
const CHOICES = ["select", "radio"];

/**
 * `forms-builder`
 * The forms plugin's screen (spec/07 7.1a): every form the site can show, a builder with a live preview, and what people
 * sent. Forms that come with a plugin open read-only and are copied to change them. It reaches the server only through
 * `pluginHost`.
 *
 * A plugin whose records are forms of another kind extends it (quiz does): the statics below say what differs.
 * @element forms-builder
 */
export class FormsBuilder extends I18NMixin(LitElement) {
  static get tag() {
    return "forms-builder";
  }

  /** The block a page shows one with, and the attribute that names which. */
  static get block() {
    return { tag: "forms-form", attribute: "form" };
  }

  /** What is saved. */
  static get edited() {
    return ["title", "description", "fields", "submitLabel", "confirmation", "open", "keepDays", "from"];
  }

  static get types() {
    return TYPE_WORDS;
  }

  /** What each request is called on the server. */
  static get operations() {
    return { list: "formsList", get: "formsGet", create: "formsCreate", update: "formsUpdate", copy: "formsCopy", delete: "formsDelete", sent: "formsSubmissions", deleteSent: "formsSubmissionsDelete", export: "formsExport", import: "formsImport" };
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

  static get properties() {
    return {
      /** set by the page that hosts this screen, before it is added */
      pluginHost: { type: Object, attribute: false },
      _forms: { state: true },
      _form: { state: true },
      _pages: { state: true },
      _sent: { state: true },
      _find: { state: true },
      _picked: { state: true },
      _full: { state: true },
      _knowsVisitors: { state: true },
      _error: { state: true },
      _busy: { state: true },
      _loading: { state: true },
      _confirm: { state: true },
    };
  }

  constructor() {
    super();
    this.pluginHost = null;
    this._forms = [];
    this._form = null;
    this._pages = [];
    this._sent = null;
    this._find = "";
    this._picked = [];
    this._full = false;
    // whether this site's visitors are signed in, so a form can be from them
    this._knowsVisitors = false;
    this._error = "";
    this._busy = false;
    this._loading = false;
    this._confirm = "";
    this._saved = "";
    this._timer = null;
    this._asked = 0;
    this.t = this.t || {};
    this.t = {
      ...this.t,
      newForm: "New",
      untitled: "Untitled",
      back: "Back to list",
      loading: "Loading…",
      open: "Open",
      edit: "Edit",
      makeCopy: "Make a copy",
      copyTitle: "{title} (copy)",
      embed: "Embed in page",
      createPage: "Create as new page",
      typePageTitle: "Type page title to create page",
      delete: "Delete",
      cancel: "Cancel",
      save: "Save",
      saved: "Saved",
      deleted: "Deleted {title}",
      confirmDelete: "Delete {label}? This cannot be undone.",
      usedOn: "These pages show it, and will have nothing in its place: {pages}.",
      takesAlong: "Its submissions are deleted too: {count}.",
      plugin: "Plugin",
      readOnly: "This form comes with {title} and is read-only. Make a copy to change it.",
      discardAsk: "Discard your unsaved changes?",
      discard: "Discard",
      keepEditing: "Keep editing",
      title: "Title",
      description: "Description",
      questions: "Questions",
      question: "Question",
      type: "Type",
      help: "Hint",
      required: "Required",
      choices: "Choices, one on each line",
      lowest: "Lowest",
      highest: "Highest",
      add: "Add",
      remove: "Remove",
      moveUp: "Move up",
      moveDown: "Move down",
      typeText: "Short answer",
      typeTextarea: "Long answer",
      typeEmail: "Email",
      typeNumber: "Number",
      typeDate: "Date",
      typeSelect: "Dropdown",
      typeRadio: "Multiple choice",
      typeCheckbox: "Checkbox",
      typeCalculation: "Calculation",
      typeStep: "Page break",
      formula: "Formula",
      decimals: "Decimal places",
      worth: "Number for each choice, one on each line",
      show: "Show",
      always: "Always",
      whenAll: "When all of these are true",
      whenAny: "When any of these is true",
      condition: "Compare",
      answer: "Value",
      testIs: "is",
      testNot: "is not",
      testAbove: "is more than",
      testBelow: "is less than",
      testFilled: "Answered",
      testEmpty: "Not set",
      settings: "Settings",
      from: "Who is it from?",
      fromContact: "Name and email required",
      fromAnonymous: "Anonymous",
      fromSignedIn: "The person signed in",
      submitLabel: "Button text",
      confirmation: "Message after sending",
      keepDays: "Delete submissions after (days)",
      keepHint: "Leave empty to keep submissions until you delete them.",
      closed: "Closed",
      preview: "Preview",
      submissions: "Submissions",
      noneFound: "No results found.",
      privateNote: "Only people who can edit this site see this",
      full: "There is no room for more submissions. Delete some to make room.",
      search: "Search",
      selectOne: "Select {title}",
      deletePicked: "Delete selected ({count})",
      deletePerson: "Delete all from this person",
      confirmPicked: "Delete the selected submissions? This cannot be undone.",
      confirmPerson: "Delete everything {email} sent, with every form? This cannot be undone.",
      deletedCount: "Deleted {count} items",
      deletedOne: "Deleted 1 item",
      exportCsv: "Export CSV",
      exportJson: "Export JSON",
      import: "Import",
      importedCount: "Added {count} items",
      previous: "Previous",
      next: "Next",
      pageOf: "Page {page} of {pages}",
      yes: "Yes",
      no: "No",
      ...this.constructor.words,
    };
    this.registerLocalization({
      context: this,
      // both elements read one list of words
      namespace: "forms",
      localesPath: new URL("./locales", import.meta.url).href,
      locales: LOCALES,
    });
    if (this.constructor.wordFiles) this.registerLocalization({ context: this, ...this.constructor.wordFiles, keys: Object.keys(this.constructor.words) });
  }

  static get styles() {
    return [
      ...HaxUiAdminStyles,
      css`
        :host {
          display: block;
          container: forms / inline-size;
          font-family: var(--hax-ui-admin-font-family);
          font-size: var(--hax-ui-admin-font-size);
          line-height: 1.4;
          color: var(--hax-ui-text);
        }
        * {
          box-sizing: border-box;
        }
        h4,
        h5,
        p {
          margin: 0;
        }
        h4 {
          font-size: var(--hax-ui-admin-font-size-lg);
        }
        h4:focus {
          outline: none;
        }
        h5 {
          font-size: var(--hax-ui-admin-font-size);
        }
        .bar {
          display: flex;
          flex-wrap: wrap;
          align-items: center;
          gap: var(--hax-ui-gap-md);
          margin-bottom: var(--ddd-spacing-4);
        }
        .bar h4 {
          flex: 1 1 200px;
          overflow-wrap: anywhere;
        }
        ul {
          list-style: none;
          margin: 0;
          padding: 0;
          border: 1px solid var(--hax-ui-line);
          border-radius: var(--hax-ui-radius-lg);
        }
        li {
          display: flex;
          flex-wrap: wrap;
          align-items: center;
          gap: var(--hax-ui-gap-md) var(--ddd-spacing-4);
          padding: var(--ddd-spacing-3) var(--ddd-spacing-4);
        }
        li + li {
          border-top: 1px solid var(--hax-ui-line);
        }
        .what {
          flex: 1 1 240px;
          min-width: 0;
        }
        .what strong {
          display: block;
          overflow-wrap: anywhere;
        }
        .muted {
          color: var(--hax-ui-text-muted);
          font-size: var(--hax-ui-admin-font-size-xs);
        }
        .actions {
          display: flex;
          flex-wrap: wrap;
          gap: var(--hax-ui-gap-md);
        }
        .confirm {
          flex: 1 1 100%;
          padding: var(--ddd-spacing-3);
          border-radius: var(--hax-ui-radius);
          background-color: var(--hax-ui-danger-soft);
        }
        .confirm:focus {
          outline: none;
        }
        .confirm p {
          margin-bottom: var(--hax-ui-gap-md);
        }
        .notice {
          margin-bottom: var(--ddd-spacing-4);
          padding: var(--ddd-spacing-3) var(--ddd-spacing-4);
          border-radius: var(--hax-ui-radius);
          color: var(--hax-ui-info);
          background-color: var(--hax-ui-info-soft);
        }
        .notice.error {
          color: var(--hax-ui-danger);
          background-color: var(--hax-ui-danger-soft);
        }
        .work {
          display: grid;
          grid-template-columns: minmax(280px, 380px) minmax(0, 1fr);
          align-items: start;
          gap: var(--ddd-spacing-5);
        }
        @container forms (max-width: 720px) {
          .work {
            grid-template-columns: minmax(0, 1fr);
          }
        }
        .form,
        .group {
          display: flex;
          flex-direction: column;
          gap: var(--ddd-spacing-3);
          min-width: 0;
        }
        .group {
          padding-top: var(--ddd-spacing-3);
          border-top: 1px solid var(--hax-ui-line);
        }
        .head {
          display: flex;
          align-items: center;
          justify-content: space-between;
          gap: var(--hax-ui-gap-md);
        }
        .checks {
          display: grid;
          grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
          gap: 0 var(--hax-ui-gap-md);
        }
        simple-fields-field {
          margin: 0;
        }
        simple-fields-field::part(label),
        simple-fields-field::part(fieldset-legend) {
          position: absolute;
          width: 1px;
          height: 1px;
          overflow: hidden;
          clip: rect(0 0 0 0);
          white-space: nowrap;
        }
        .field {
          min-width: 0;
        }
        .label {
          display: block;
          margin-bottom: var(--hax-ui-gap);
          font-weight: var(--ddd-font-weight-medium, 500);
        }
        .check {
          display: flex;
          flex-direction: row-reverse;
          align-items: center;
          justify-content: flex-end;
          gap: var(--hax-ui-gap-md);
          min-height: var(--hax-ui-row-height);
        }
        .check .label {
          margin: 0;
          cursor: pointer;
        }
        .check simple-fields-field {
          flex: none;
          min-height: 0;
          padding: 0;
          border: 0;
        }
        .rule {
          display: grid;
          grid-template-columns: repeat(2, minmax(0, 1fr));
          gap: var(--hax-ui-gap-md);
          padding: var(--ddd-spacing-3);
          border: 1px solid var(--hax-ui-line);
          border-radius: var(--hax-ui-radius);
        }
        .rule .wide {
          grid-column: 1 / -1;
        }
        .rule .rule {
          border-style: dashed;
        }
        .rule .hax-ui-btn {
          justify-self: start;
        }
        .preview {
          min-width: 0;
          padding: var(--ddd-spacing-4);
          border: 1px solid var(--hax-ui-line);
          border-radius: var(--hax-ui-radius-lg);
          background-color: var(--hax-ui-surface);
        }
        .preview h5 {
          margin-bottom: var(--ddd-spacing-3);
        }
        .cards {
          border: 0;
        }
        .cards > li {
          align-items: flex-start;
          padding: var(--ddd-spacing-4);
          border: 1px solid var(--hax-ui-line);
          border-radius: var(--hax-ui-radius-lg);
        }
        .cards > li + li {
          margin-top: var(--ddd-spacing-3);
        }
        dl {
          margin: var(--ddd-spacing-2) 0 0;
        }
        dt {
          color: var(--hax-ui-text-muted);
          font-size: var(--hax-ui-admin-font-size-xs);
        }
        dd {
          margin: 0 0 var(--ddd-spacing-2);
          white-space: pre-line;
          overflow-wrap: anywhere;
        }
        .cards simple-fields-field {
          flex: none;
          min-height: 0;
          padding: 0;
          border: 0;
        }
        .cards a {
          color: light-dark(var(--ddd-theme-default-link), var(--ddd-theme-default-linkLight));
        }
        .find {
          flex: 1 1 220px;
          max-width: 420px;
        }
        .bar .find {
          margin: 0;
        }
      `,
    ];
  }

  firstUpdated(changed) {
    if (super.firstUpdated) super.firstUpdated(changed);
    if (this.pluginHost) this._start();
  }

  disconnectedCallback() {
    globalThis.removeEventListener("haxcms-create-node", this._leave);
    clearTimeout(this._timer);
    this._asked++;
    super.disconnectedCallback();
  }

  updated(changed) {
    if (super.updated) super.updated(changed);
    // keyboard and screen reader users land on what just opened
    const moved = ["_form", "_sent"].some((k) => changed.has(k) && !!changed.get(k) !== !!this[k]);
    if (moved && this._moved) {
      this._moved = false;
      this._focus(this._form || this._sent ? "h4" : ".bar button");
    }
    if (changed.has("_confirm") && this._confirm) this._focus(".confirm");
  }

  _focus(selector) {
    const el = this.renderRoot.querySelector(selector);
    if (el) el.focus();
  }

  /** A word, or the one that stands in for it. */
  _w(key) {
    return this.t[this.constructor.instead[key] || key];
  }

  // ---- the server ----
  _call(what, asking) {
    return this.pluginHost.call(this.constructor.operations[what], asking);
  }

  async _start() {
    await this._load();
    const { form, sent } = this.pluginHost.query || {};
    const wanted = this._forms.find((f) => f.uuid === (form || sent));
    if (wanted && !this._form && !this._sent) {
      if (sent) this._openSent(wanted, false);
      else this._open(wanted, false);
    }
  }

  async _load() {
    this._loading = true;
    try {
      const { forms, kept, most, knowsVisitors } = await this._call("list");
      this._forms = forms;
      this._full = kept >= most;
      this._knowsVisitors = knowsVisitors === true;
    } catch (e) {
      this._error = e.message;
    }
    this._loading = false;
  }

  /** Run something against the server, one at a time, showing what it refuses. */
  async _do(work) {
    if (this._busy) return;
    this._busy = true;
    this._error = "";
    try {
      await work();
    } catch (e) {
      this._error = e.message;
    }
    this._busy = false;
  }

  // ---- moving between the list and one form ----
  _open(form, moved = true) {
    this._error = "";
    this._confirm = "";
    this._moved = moved;
    this._form = structuredClone(form);
    this._saved = this._shape();
    this.pluginHost.setQuery(form.uuid ? { form: form.uuid } : {});
  }

  async _usedOn(uuid) {
    try {
      return (await this._call("get", { params: { id: uuid } })).pages;
    } catch {
      return [];
    }
  }

  _blank() {
    return { title: "", description: "", from: "contact", fields: [], submitLabel: "", confirmation: "", open: true, keepDays: 0 };
  }

  _blankQuestion() {
    return { type: "text", label: "", help: "", required: false };
  }

  _new() {
    this._open(this._blank());
  }

  _close() {
    clearTimeout(this._timer);
    this._asked++;
    this._moved = true;
    this._form = null;
    this._sent = null;
    this._error = "";
    this._confirm = "";
    this.pluginHost.setUnsaved(false);
    this.pluginHost.setQuery({});
  }

  /** Back to the list; with something unsaved, only once the person says so. */
  _back() {
    if (this._form && !this._form.shipped && this._shape() !== this._saved && this._confirm !== "leave") {
      this._confirm = "leave";
      return;
    }
    this._close();
  }

  /** What would be saved, to tell whether anything changed. */
  _shape() {
    return JSON.stringify(this.constructor.edited.map((k) => this._form[k]));
  }

  // ---- changing a form ----
  _set(values) {
    if (Object.entries(values).every(([k, v]) => JSON.stringify(v) === JSON.stringify(this._form[k]))) return;
    this._form = { ...this._form, ...values };
    this.pluginHost.setUnsaved(!this._form.shipped && this._shape() !== this._saved);
  }

  _changeQuestion(at, values) {
    this._set({ fields: this._form.fields.map((f, i) => (i === at ? { ...f, ...values } : f)) });
  }

  /** Whether an entry can be a page break, or depend on what is above it. */
  get _hasLogic() {
    return "step" in this.constructor.types;
  }

  /** The name the next question gets. It has one before it is saved, so a condition or a formula can speak of it. */
  get _nextName() {
    const used = [...this._form.fields, ...(this._form.retired || [])].map((f) => Number(String(f.name || "f0").slice(1)) || 0);
    return `f${Math.max((this._form.next || 1) - 1, ...used) + 1}`;
  }

  async _addQuestion() {
    this._set({ fields: [...this._form.fields, { ...(this._hasLogic ? { name: this._nextName } : {}), ...this._blankQuestion() }] });
    await this.updateComplete;
    const cards = this.renderRoot.querySelectorAll(".question");
    const field = cards[cards.length - 1].querySelector("simple-fields-field");
    await field.updateComplete;
    field.focus();
  }

  async _move(at, by) {
    const fields = [...this._form.fields];
    const [one] = fields.splice(at, 1);
    fields.splice(at + by, 0, one);
    this._set({ fields });
    // the button pressed goes with its question
    await this.updateComplete;
    const card = this.renderRoot.querySelectorAll(".question")[at + by];
    const button = card.querySelector(by < 0 ? ".up" : ".down");
    (button.disabled ? card.querySelector(by < 0 ? ".down" : ".up") : button).focus();
  }

  _save() {
    return this._do(async () => {
      const id = this._form.uuid;
      const body = Object.fromEntries(this.constructor.edited.map((k) => [k, this._form[k]]));
      const { form } = id ? await this._call("update", { params: { id }, body }) : await this._call("create", { body });
      this._form = form;
      this._saved = this._shape();
      this.pluginHost.setUnsaved(false);
      this.pluginHost.setQuery({ form: form.uuid });
      this.pluginHost.notify(this.t.saved, "success");
      await this._load();
    });
  }

  _copy(form) {
    return this._do(async () => {
      const made = await this._call("copy", { params: { id: form.uuid }, body: { title: fill(this.t.copyTitle, { title: form.title }) } });
      await this._load();
      this._open(made.form);
    });
  }

  async _askDelete(form) {
    this._pages = await this._usedOn(form.uuid);
    this._confirm = form.uuid;
  }

  _delete(form) {
    return this._do(async () => {
      await this._call("delete", { params: { id: form.uuid } });
      this._confirm = "";
      this.pluginHost.notify(fill(this.t.deleted, { title: form.title }), "success");
      await this._load();
      await this.updateComplete;
      this._focus(".bar button");
    });
  }

  // ---- what people sent ----
  _openSent(form, moved = true) {
    this._error = "";
    this._confirm = "";
    this._find = "";
    this._picked = [];
    this._moved = moved;
    this._sent = { form, questions: [], items: [], total: 0, page: 1, pageSize: 25, loading: true };
    this.pluginHost.setQuery({ sent: form.uuid });
    return this._read(1);
  }

  async _read(page) {
    const asked = ++this._asked;
    try {
      const answer = await this._call("sent", { params: { id: this._sent.form.uuid }, query: { page, ...(this._find.trim() ? { q: this._find.trim() } : {}) } });
      if (asked !== this._asked || !this._sent) return;
      // the last one on a page was deleted
      if (!answer.items.length && page > 1) return this._read(page - 1);
      this._sent = { ...answer, form: { ...this._sent.form, ...answer.form }, loading: false };
      this._picked = this._picked.filter((id) => answer.items.some((s) => s.id === id));
    } catch (e) {
      if (asked === this._asked) this._error = e.message;
    }
  }

  _look(words) {
    if ((words || "") === this._find) return;
    this._find = words || "";
    clearTimeout(this._timer);
    this._timer = setTimeout(() => this._read(1), 300);
  }

  _pick(id, on) {
    if (this._picked.includes(id) === on) return;
    this._picked = on ? [...this._picked, id] : this._picked.filter((x) => x !== id);
  }

  _deleteSent(body) {
    return this._do(async () => {
      const { deleted } = await this._call("deleteSent", { body });
      this._confirm = "";
      this._picked = [];
      this.pluginHost.notify(deleted === 1 ? this.t.deletedOne : fill(this.t.deletedCount, { count: deleted }), "success");
      await this._read(this._sent.page);
      await this._load();
      this._focus("h4");
    });
  }

  _export(format) {
    return this._do(async () => {
      const { name, type, content } = await this._call("export", { params: { id: this._sent.form.uuid }, query: { format } });
      // the mark a spreadsheet needs to read accents
      const url = URL.createObjectURL(new Blob([format === "csv" ? "\ufeff" : "", content], { type }));
      const link = Object.assign(globalThis.document.createElement("a"), { href: url, download: name });
      link.click();
      setTimeout(() => URL.revokeObjectURL(url), 10000);
    });
  }

  // ---- bringing forms in from a file ----
  _chooseFile() {
    const input = Object.assign(globalThis.document.createElement("input"), { type: "file", accept: ".json,application/json" });
    input.addEventListener("change", () => input.files[0] && this._import(input.files[0]), { once: true });
    input.click();
  }

  _import(file) {
    return this._do(async () => {
      let body = {};
      try {
        body = JSON.parse(await file.text());
      } catch {
        // the server says what is wrong with it
      }
      const { forms, submissions, noRoom, refused } = await this._call("import", { body });
      await this._load();
      this.pluginHost.notify(fill(this.t.importedCount, { count: forms.added + submissions.added }), "success");
      this._error = [noRoom ? this._w("full") : "", ...refused.map((r) => [r.title, r.error].filter(Boolean).join(": "))].filter(Boolean).join(" ");
    });
  }

  // ---- putting a form on a page ----
  _leave() {
    globalThis.dispatchEvent(new CustomEvent("simple-modal-hide", { bubbles: true, composed: true, cancelable: true, detail: {} }));
  }

  /** Open the page for editing with the form in it. Nothing is saved until the person saves the page. */
  async _embed(form) {
    const cms = globalThis.HAXCMS && globalThis.HAXCMS.requestAvailability();
    const hax = globalThis.HaxStore && globalThis.HaxStore.requestAvailability();
    if (!cms || !hax) return;
    this._leave();
    cms.store.editMode = true;
    // the page's editor is ready once it holds the page
    for (let i = 0; i < 50 && !(hax.editMode && hax.activeHaxBody && hax.activeHaxBody.children.length); i++) await new Promise((r) => { setTimeout(r, 100); });
    if (hax.activeHaxBody) hax.activeHaxBody.haxInsert(this.constructor.block.tag, "", { [this.constructor.block.attribute]: form.uuid }, null);
  }

  /** Ask for a title the way every new page does, then make the page with the form on it. */
  _createPage(form) {
    const merlin = globalThis.SuperDaemonManager && globalThis.SuperDaemonManager.requestAvailability();
    if (!merlin) return;
    globalThis.removeEventListener("haxcms-create-node", this._leave);
    globalThis.addEventListener("haxcms-create-node", this._leave, { once: true });
    const { tag, attribute } = this.constructor.block;
    merlin.waveWand([null, "CMS", { type: "sibling", templateContent: `<${tag} ${attribute}="${form.uuid}"></${tag}>` }, "create-page", "create-page", "", this.t.typePageTitle], null, null);
  }

  // ---- drawing ----
  _button(icon, label, run, { kind = "", name = "", disabled = false } = {}) {
    return html`<button type="button" class="hax-ui-btn ${kind}" aria-label="${name ? `${label}: ${name}` : nothing}" ?disabled="${disabled || this._busy}" @click="${run}"><simple-icon-lite icon="${icon}" aria-hidden="true"></simple-icon-lite>${label}</button>`;
  }

  /** One field with its label above it, or beside a checkbox. The field's own label is what assistive tech reads. */
  _field(type, label, value, change, more = {}) {
    // a box to tick; with choices, it is a list of them
    const check = type === "checkbox" && !more.options;
    const off = !!(this._form && this._form.shipped);
    const spoken = more.name ? `${label}: ${more.name}` : label;
    return html`<div class="field ${check ? "check" : ""} ${more.wide ? "wide" : ""}">
      <span class="label" aria-hidden="true" @click="${check && !off ? () => change(!value) : nothing}">${label}</span>
      <simple-fields-field
        class="hax-ui-simple-field ${check ? "" : "compact"}"
        type="${type}"
        label="${spoken}"
        .itemsList="${more.options || []}"
        .value="${value}"
        ?required="${!!more.required}"
        ?disabled="${off}"
        min="${more.min ?? nothing}"
        max="${more.max ?? nothing}"
        @value-changed="${(e) => change(e.detail.value)}"
      ></simple-fields-field>
    </div>`;
  }

  /** A question, asked in place, with what to press. */
  _ask(text, yes, run) {
    return html`<div class="confirm" role="alertdialog" tabindex="-1" aria-labelledby="ask">
      <p id="ask">${text}</p>
      <div class="actions">${this._button(HaxUiAdminIcons.delete, yes, run, { kind: "danger-fill" })} ${this._button("icons:close", this._confirm === "leave" ? this.t.keepEditing : this.t.cancel, () => { this._confirm = ""; })}</div>
    </div>`;
  }

  _actions(form) {
    return html`
      ${this._button("hax:embed", this.t.embed, () => this._embed(form), { name: form.title })}
      ${this._button(HaxUiAdminIcons.add, this.t.createPage, () => this._createPage(form), { name: form.title })}
      ${this._button(HaxUiAdminIcons.copy, this.t.makeCopy, () => this._copy(form), { name: form.title })}
    `;
  }

  _renderRow(form) {
    return html`<li>
      <div class="what">
        <strong>${form.title}</strong>
        <span class="muted">${this._w("submissions")}: ${form.submissions}${form.open ? "" : ` · ${this.t.closed}`}</span>
      </div>
      ${form.shipped ? html`<span class="hax-ui-pill" data-tone="muted">${this.t.plugin}: ${form.shipped.title}</span>` : nothing}
      <div class="actions">
        ${this._button("icons:inbox", this._w("submissions"), () => this._openSent(form), { name: form.title })}
        ${form.shipped
          ? this._button(HaxUiAdminIcons.preview, this.t.open, () => this._open(form), { name: form.title })
          : this._button(HaxUiAdminIcons.edit, this.t.edit, () => this._open(form), { name: form.title })}
        ${this._actions(form)}
        ${form.shipped ? nothing : this._button(HaxUiAdminIcons.delete, this.t.delete, () => this._askDelete(form), { kind: "danger", name: form.title })}
      </div>
      ${this._confirm === form.uuid
        ? this._ask([fill(this.t.confirmDelete, { label: form.title }), form.submissions ? fill(this._w("takesAlong"), { count: form.submissions }) : "", this._pages.length ? fill(this.t.usedOn, { pages: this._pages.map((p) => p.title).join(", ") }) : ""].filter(Boolean).join(" "), this.t.delete, () => this._delete(form))
        : nothing}
    </li>`;
  }

  _renderList() {
    return html`
      <div class="bar">${this._button(HaxUiAdminIcons.add, this.t.newForm, () => this._new(), { kind: "primary" })}
        ${this.constructor.operations.import ? this._button("icons:file-upload", this.t.import, () => this._chooseFile()) : nothing}</div>
      ${this._full ? html`<p class="notice error">${this._w("full")}</p>` : nothing}
      ${this._loading && !this._forms.length ? html`<p role="status">${this.t.loading}</p>` : html`<ul>${this._forms.map((f) => this._renderRow(f))}</ul>`}
    `;
  }

  /** Set a number a question may have, or take it off. */
  _setNumber(at, key, value) {
    const { [key]: _old, ...left } = this._form.fields[at];
    this._set({ fields: this._form.fields.map((f, i) => (i !== at ? f : value === "" || value === null || value === undefined ? left : { ...left, [key]: Number(value) })) });
  }

  // ---- formulas and conditions ----
  /** What an entry is called in a list, and its place when it has no words yet. */
  _called(q) {
    return q.label.trim() || `${this.t.question} ${this._form.fields.indexOf(q) + 1}`;
  }

  /** The questions above one that a formula can use, each with what stands for it there: its words, when only it has them. */
  _countable(at) {
    const above = this._form.fields.slice(0, at);
    return above.filter((q) => COUNTED.includes(q.type)).map((q) => {
      const words = q.label.trim();
      const plain = words !== "" && !/[{}]/.test(words) && !/^f\d+$/.test(words) && above.filter((x) => x.label.trim() === words).length === 1;
      return { name: q.name, words: plain ? words : q.name };
    });
  }

  /** A formula with {f1} said as the question's words, and back. */
  _formulaShown(q, at) {
    const all = this._countable(at);
    return (q.formula || "").replace(/\{(f\d+)\}/g, (whole, name) => { const x = all.find((y) => y.name === name); return x ? `{${x.words}}` : whole; });
  }

  _formulaKept(text, at) {
    const all = this._countable(at);
    return String(text || "").replace(/\{([^{}]*)\}/g, (whole, words) => { const x = all.find((y) => y.words === words.trim()); return x ? `{${x.name}}` : whole; });
  }

  async _insert(at, name) {
    const { formula = "" } = this._form.fields[at];
    this._changeQuestion(at, { formula: `${formula}${formula && !/\s$/.test(formula) ? " " : ""}{${name}}` });
    await this.updateComplete;
    this._focusIn(at, '[data-key="formula"]');
  }

  _focusIn(at, selector) {
    const el = this.renderRoot.querySelectorAll(".question")[at].querySelector(`${selector} simple-fields-field`);
    if (el) el.focus();
  }

  _renderFormula(q, at, name) {
    return html`<div class="wide" data-key="formula">${this._field("textarea", this.t.formula, this._formulaShown(q, at), (text) => this._changeQuestion(at, { formula: this._formulaKept(text, at) }), { required: true, name })}</div>
      <p class="muted wide" dir="ltr">+ - * / ( ) min( , ) max( , ) round( )</p>
      ${this._form.shipped ? nothing : html`<div class="actions wide">${this._countable(at).map((x) => this._button(HaxUiAdminIcons.add, x.words, () => this._insert(at, x.name), { kind: "ghost", name: `${this.t.formula} ${at + 1}` }))}</div>`}
      ${this._field("number", this.t.decimals, q.decimals ?? 2, (v) => this._setNumber(at, "decimals", v), { name, min: 0, max: 6 })}`;
  }

  /** A rule about a question, as it starts: its first choice, a checked box, or that it was answered. */
  _rule(field) {
    const q = this._form.fields.find((x) => x.name === field);
    if (CHOICES.includes(q.type)) return { field, test: "is", value: ((q.options || []).find((o) => o.trim()) || "").trim() };
    return q.type === "checkbox" ? { field, test: "is", value: "true" } : { field, test: "filled" };
  }

  _setRules(at, showWhen) {
    if (showWhen) return this._changeQuestion(at, { showWhen });
    const { showWhen: _gone, ...left } = this._form.fields[at];
    return this._set({ fields: this._form.fields.map((f, i) => (i === at ? left : f)) });
  }

  /** When an entry is shown: always, or by the answers to what is above it. */
  _renderWhen(q, at, name) {
    const above = this._form.fields.slice(0, at).filter((x) => TESTS[x.type]);
    const when = q.showWhen && (q.showWhen.rules || []).length ? q.showWhen : null;
    if (!this._hasLogic || (!above.length && !when)) return nothing;
    return this._renderGroup(when, (next) => this._setRules(at, next), above, name, `${name}, ${this.t.show}`);
  }

  /** All or any of some rules. At the top it can be Always, and hold groups of the other kind. */
  _renderGroup(when, set, above, name, spoken, inGroup = false) {
    const rules = when ? when.rules : [];
    const match = when ? when.match || "all" : "";
    const fresh = () => this._rule(above[above.length - 1].name);
    const pick = (to) => {
      if ((to || "") === match || (inGroup && !to)) return;
      set(to ? { match: to, rules: rules.length ? rules : [fresh()] } : null);
    };
    // the last one taken out takes the list with it
    const change = (i, next) => { const left = rules.flatMap((r, n) => (n !== i ? [r] : next ? [next] : [])); set(left.length ? { match, rules: left } : null); };
    const room = when && above.length && rules.length < 20 && !(this._form && this._form.shipped);
    const other = match === "all" ? "any" : "all";
    return html`${this._field("select", this.t.show, match, pick, { wide: true, name: inGroup ? spoken : name, options: [...(inGroup ? [] : [{ value: "", text: this.t.always }]), { value: "all", text: this.t.whenAll }, { value: "any", text: this.t.whenAny }] })}
      ${rules.map((r, i) => (r.rules
        ? html`<div class="rule wide" role="group" aria-label="${`${spoken} ${i + 1}`}">${this._renderGroup(r, (next) => change(i, next), above, name, `${spoken} ${i + 1}`, true)}</div>`
        : this._renderRule(r, (next) => change(i, next), above, `${spoken} ${i + 1}`)))}
      ${room
        ? html`<div class="actions wide">${this._button(HaxUiAdminIcons.add, this.t.add, () => set({ match, rules: [...rules, fresh()] }), { kind: "ghost", name: spoken })}
            ${inGroup ? nothing : this._button(HaxUiAdminIcons.add, other === "any" ? this.t.whenAny : this.t.whenAll, () => set({ match, rules: [...rules, { match: other, rules: [fresh()] }] }), { kind: "ghost", name: spoken })}</div>`
        : nothing}`;
  }

  _renderRule(r, set, above, name) {
    const on = above.find((x) => x.name === r.field);
    const tests = on ? TESTS[on.type] : [];
    const needs = !["filled", "empty"].includes(r.test);
    const yesNo = [{ value: "true", text: this.t.yes }, { value: "false", text: this.t.no }];
    const choices = on && on.type === "checkbox" ? yesNo : on && CHOICES.includes(on.type) ? [...new Set((on.options || []).map((o) => o.trim()).filter(Boolean))].map((o) => ({ value: o, text: o })) : null;
    // what it asks about was moved below it, taken off or renamed: it is shown as empty, and saving says so
    const listed = (options, value) => (options.some((o) => o.value === value) ? options : [{ value, text: "–" }, ...options]);
    const kind = on && ["number", "calculation"].includes(on.type) ? "number" : on && on.type === "date" ? "date" : "text";
    return html`<div class="rule wide" role="group" aria-label="${name}">
      ${this._field("select", this.t.question, r.field, (field) => field && field !== r.field && set(this._rule(field)), { wide: true, name, options: listed(above.map((x) => ({ value: x.name, text: this._called(x) })), r.field) })}
      ${tests.length > 1 ? this._field("select", this.t.condition, r.test, (test) => test && test !== r.test && set({ ...r, test, value: ["filled", "empty"].includes(test) ? undefined : r.value ?? (choices ? choices[0] && choices[0].value : "") }), { wide: !needs, name, options: tests.map((t) => ({ value: t, text: this.t[TEST_WORDS[t]] })) }) : nothing}
      ${needs && on ? this._field(choices ? "select" : kind, this.t.answer, r.value ?? "", (value) => String(value ?? "") !== String(r.value ?? "") && set({ ...r, value: String(value ?? "") }), { wide: tests.length < 2, name, required: true, ...(choices ? { options: listed(choices, r.value ?? "") } : {}) }) : nothing}
      ${this._form.shipped ? nothing : this._button("icons:close", this.t.remove, () => set(null), { kind: "ghost", name })}
    </div>`;
  }

  /** What there is to say about a question besides its words and type. */
  _renderDetails(q, at, name) {
    if (this._hasLogic && SILENT.includes(q.type)) {
      return html`${q.type === "calculation" ? this._renderFormula(q, at, name) : nothing}
        ${this._field("text", this.t.help, q.help || "", (help) => this._changeQuestion(at, { help: help || "" }), { wide: true, name })}
        ${this._renderWhen(q, at, name)}`;
    }
    const sums = this._hasLogic && (q.worth || this._form.fields.some((x, i) => i > at && x.type === "calculation"));
    return html`${CHOICES.includes(q.type) ? this._field("textarea", this.t.choices, (q.options || []).join("\n"), (value) => this._changeQuestion(at, { options: String(value || "").split("\n") }), { wide: true, required: true, name }) : nothing}
      ${CHOICES.includes(q.type) && sums ? this._field("textarea", this.t.worth, (q.worth || []).map((n) => n ?? "").join("\n"), (value) => this._changeQuestion(at, { worth: String(value || "").trim() === "" ? undefined : String(value).split("\n") }), { wide: true, name }) : nothing}
      ${q.type === "number" ? html`${this._field("number", this.t.lowest, q.min ?? "", (v) => this._setNumber(at, "min", v), { name })}${this._field("number", this.t.highest, q.max ?? "", (v) => this._setNumber(at, "max", v), { name })}` : nothing}
      ${this._field("text", this.t.help, q.help || "", (help) => this._changeQuestion(at, { help: help || "" }), { wide: true, name })}
      ${this._field("checkbox", this.t.required, q.required === true, (required) => this._changeQuestion(at, { required: required === true }), { wide: true, name })}
      ${this._renderWhen(q, at, name)}`;
  }

  _renderQuestion(q, at) {
    const name = `${this.t.question} ${at + 1}`;
    const last = this._form.fields.length - 1;
    return html`<div class="rule question" role="group" aria-label="${name}">
      ${this._field("text", this._hasLogic && SILENT.includes(q.type) ? this.t.title : this.t.question, q.label, (label) => this._changeQuestion(at, { label: label || "" }), { wide: true, required: true, name: String(at + 1) })}
      ${this._field("select", this.t.type, q.type, (type) => type && type !== q.type && this._changeQuestion(at, { type }), { wide: true, name, options: Object.entries(this.constructor.types).map(([value, key]) => ({ value, text: this.t[key] })) })}
      ${this._renderDetails(q, at, name)}
      ${this._form.shipped
        ? nothing
        : html`<div class="actions wide">
            ${this._button("icons:arrow-upward", this.t.moveUp, () => this._move(at, -1), { kind: "ghost up", name, disabled: at === 0 })}
            ${this._button("icons:arrow-downward", this.t.moveDown, () => this._move(at, 1), { kind: "ghost down", name, disabled: at === last })}
            ${this._button("icons:close", this.t.remove, () => this._set({ fields: this._form.fields.filter((_, i) => i !== at) }), { kind: "ghost", name })}
          </div>`}
    </div>`;
  }

  /** The form as a page would draw it: a question with no words yet is left out. */
  get _draft() {
    const form = this._form;
    const tidy = (q, i) => {
      const said = { ...q, name: q.name || `new${i}`, options: undefined };
      if (!CHOICES.includes(q.type)) return said;
      // each choice with its number, as the server pairs them
      const pairs = new Map();
      (q.options || []).forEach((o, n) => { if (o.trim() && !pairs.has(o.trim())) pairs.set(o.trim(), (q.worth || [])[n]); });
      return { ...said, options: [...pairs.keys()], ...(q.worth ? { worth: [...pairs.values()].map((n) => (String(n ?? "").trim() === "" || Number.isNaN(Number(n)) ? null : Number(n))) } : {}) };
    };
    return { ...form, title: form.title || this.t.untitled, fields: form.fields.map(tidy).filter((q) => q.label.trim() !== "") };
  }

  _renderFrom(form) {
    return html`${this._field("select", this.t.from, form.from, (from) => from && this._set({ from }), { options: [{ value: "contact", text: this.t.fromContact }, { value: "anonymous", text: this.t.fromAnonymous }, ...(this._knowsVisitors || form.from === "signed-in" ? [{ value: "signed-in", text: this.t.fromSignedIn }] : [])] })}`;
  }

  _renderSettings(form) {
    return html`${this._field("text", this.t.submitLabel, form.submitLabel, (submitLabel) => this._set({ submitLabel: submitLabel || "" }))}
            ${this._field("textarea", this.t.confirmation, form.confirmation, (confirmation) => this._set({ confirmation: confirmation || "" }))}
            ${this._field("checkbox", this.t.closed, form.open === false, (closed) => this._set({ open: closed !== true }))}
            ${this._field("number", this.t.keepDays, form.keepDays || "", (days) => this._set({ keepDays: Number(days) || 0 }), { min: 1, max: 3650 })}
            <p class="muted">${this.t.keepHint}</p>`;
  }

  _renderPreview() {
    return html`<forms-form .preview="${this._draft}"></forms-form>`;
  }

  _renderForm() {
    const form = this._form;
    const unsaved = !form.uuid || this._shape() !== this._saved;
    return html`
      <div class="bar">
        ${this._button(HaxUiAdminIcons.back, this.t.back, () => this._back())}
        <h4 tabindex="-1">${form.title || this.t.untitled}</h4>
        <div class="actions">
          ${form.uuid && !unsaved ? this._actions(form) : nothing}
          ${form.shipped ? nothing : this._button("icons:save", this.t.save, () => this._save(), { kind: "primary", disabled: !unsaved || !form.title.trim() })}
        </div>
      </div>
      ${this._confirm === "leave" ? this._ask(this.t.discardAsk, this.t.discard, () => this._close()) : nothing}
      ${form.shipped ? html`<p class="notice">${fill(this.t.readOnly, { title: form.shipped.title })}</p>` : nothing}
      <div class="work">
        <div class="form">
          ${this._field("text", this.t.title, form.title, (title) => this._set({ title: title || "" }), { required: true })}
          ${this._field("textarea", this.t.description, form.description, (description) => this._set({ description: description || "" }))}
          ${this._renderFrom(form)}
          <div class="group" role="group" aria-labelledby="questions">
            <h5 id="questions">${this.t.questions}</h5>
            ${form.fields.map((q, at) => this._renderQuestion(q, at))}
            ${form.shipped ? nothing : html`<div class="actions">${this._button(HaxUiAdminIcons.add, this.t.add, () => this._addQuestion(), { name: this.t.question })}</div>`}
          </div>
          <div class="group" role="group" aria-labelledby="settings">
            <h5 id="settings">${this.t.settings}</h5>
            ${this._renderSettings(form)}
          </div>
        </div>
        <section class="preview" aria-labelledby="preview">
          <h5 id="preview">${this.t.preview}</h5>
          ${this._renderPreview()}
        </section>
      </div>
    `;
  }

  _when(iso) {
    const lang = this.lang || globalThis.document.documentElement.lang || undefined;
    return new Date(iso).toLocaleString(lang, { dateStyle: "medium", timeStyle: "short" });
  }

  _renderSubmission(s) {
    const { questions } = this._sent;
    const said = (v) => (v === true ? this.t.yes : v === false ? this.t.no : String(v));
    const answered = questions.filter((q) => s.values[q.name] !== undefined);
    const title = s.name || this._when(s.at);
    return html`<li>
      <simple-fields-field class="hax-ui-simple-field" type="checkbox" label="${fill(this.t.selectOne, { title })}" .value="${this._picked.includes(s.id)}" @value-changed="${(e) => this._pick(s.id, e.detail.value === true)}"></simple-fields-field>
      <div class="what">
        ${s.name ? html`<strong>${s.name}</strong>` : nothing}
        ${s.email ? html`<a href="mailto:${s.email.split("@").map(encodeURIComponent).join("@")}">${s.email}</a>` : nothing}
        ${s.account && s.account !== s.name ? html`<span>${s.account}</span>` : nothing}
        <div class="muted"><time datetime="${s.at}">${this._when(s.at)}</time>${s.pageTitle ? ` · ${s.pageTitle}` : ""}</div>
        <dl>${answered.map((q) => html`<dt>${q.label}</dt><dd>${said(s.values[q.name])}</dd>`)}</dl>
      </div>
      ${s.email || s.account ? html`<div class="actions">${this._button(HaxUiAdminIcons.delete, this.t.deletePerson, () => { this._confirm = `person ${s.id}`; }, { kind: "danger", name: s.name })}</div>` : nothing}
      ${this._confirm === `person ${s.id}` ? this._ask(fill(this._w("confirmPerson"), { email: s.email || s.name }), this.t.delete, () => this._deleteSent(s.email ? { email: s.email } : { account: s.account })) : nothing}
    </li>`;
  }

  get _sentNote() {
    return this.t.privateNote;
  }

  _renderSentTools() {
    const none = !this._sent.total && this._find.trim() === "";
    return html`${this._button("icons:file-download", this.t.exportCsv, () => this._export("csv"), { disabled: none })}
          ${this._button("icons:code", this.t.exportJson, () => this._export("json"), { disabled: none })}`;
  }

  _renderSent() {
    const { form, items, total, page, pageSize, loading } = this._sent;
    const pages = Math.max(1, Math.ceil(total / pageSize));
    return html`
      <div class="bar">
        ${this._button(HaxUiAdminIcons.back, this.t.back, () => this._back())}
        <h4 tabindex="-1">${form.title}: ${this._w("submissions")}</h4>
        <div class="actions">
          ${this._renderSentTools()}
        </div>
      </div>
      <p class="notice">${this._sentNote}</p>
      <div class="bar">
        <div class="find">${this._field("text", this.t.search, this._find, (words) => this._look(words))}</div>
        ${this._button(HaxUiAdminIcons.delete, fill(this.t.deletePicked, { count: this._picked.length }), () => { this._confirm = "picked"; }, { kind: "danger", disabled: !this._picked.length })}
      </div>
      ${this._confirm === "picked" ? this._ask(this._w("confirmPicked"), this.t.delete, () => this._deleteSent({ ids: this._picked })) : nothing}
      ${loading
        ? html`<p role="status">${this.t.loading}</p>`
        : items.length
          ? html`<ul class="cards">${items.map((s) => this._renderSubmission(s))}</ul>`
          : html`<p role="status">${this.t.noneFound}</p>`}
      ${pages > 1
        ? html`<div class="bar" style="margin-top: var(--ddd-spacing-4)">
            ${this._button("icons:chevron-left", this.t.previous, () => this._read(page - 1), { disabled: page <= 1 })}
            <span role="status">${fill(this.t.pageOf, { page, pages })}</span>
            ${this._button("icons:chevron-right", this.t.next, () => this._read(page + 1), { disabled: page >= pages })}
          </div>`
        : nothing}
    `;
  }

  render() {
    return html`
      ${this._error ? html`<p class="notice error" role="alert">${this._error}</p>` : nothing}
      ${this._sent ? this._renderSent() : this._form ? this._renderForm() : this._renderList()}
    `;
  }
}

// a plugin that extends it may have loaded this file by another address
if (!globalThis.customElements.get(FormsBuilder.tag)) globalThis.customElements.define(FormsBuilder.tag, FormsBuilder);
