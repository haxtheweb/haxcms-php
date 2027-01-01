/**
 * Copyright 2026 The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 */
import { LOCALES, fill } from "./words.js";

// The site's own copies of these modules (spec/07, Authoring): one Lit, the admin's own styles, and site-view, which draws
// the preview exactly as a page will.
const MODULES = globalThis.WCGlobalBasePath || (globalThis.__appCDN ? `${globalThis.__appCDN}build/es6/node_modules/` : "/node_modules/");
const lib = (path) => import(new URL(MODULES + path, globalThis.document.baseURI).href);
const [{ LitElement, html, css, nothing }, { HaxUiAdminStyles, HaxUiAdminIcons }, { I18NMixin }] = await Promise.all([
  lib("lit/index.js"),
  lib("@haxtheweb/d-d-d/lib/HaxUiAdminStyles.js"),
  lib("@haxtheweb/i18n-manager/lib/I18NMixin.js"),
]);
// what the screen is built from: each upgrades in place when it arrives, so the list is there without waiting for them
for (const path of ["simple-icon/lib/simple-icon-lite.js", "hax-iconset/lib/simple-hax-iconset.js", "simple-fields/lib/simple-fields-field.js", "haxcms-elements/lib/ui-components/magic/site-view.js"]) {
  lib(`@haxtheweb/${path}`).catch((e) => console.warn(`views-builder: ${path} did not load`, e));
}

// how each type of field can be compared, as src/ has it, and the words for it
const OPS = { text: ["is", "isNot", "contains", "empty"], tags: ["is", "isNot", "empty"], page: ["is", "isNot", "empty"], date: ["after", "before", "lastDays", "olderThan", "empty"], number: ["is", "more", "less", "empty"], image: ["empty"] };
// a filter's value that means the page the view is on, or its tags
const THIS_PAGE = "@page";
const DAYS = ["lastDays", "olderThan"];
// how many fields visitors can filter by, as src/ has it
const MAX_CHOICES = 4;
const OP_WORDS = { is: "opIs", isNot: "opIsNot", contains: "opContains", after: "opAfter", before: "opBefore", lastDays: "opLastDays", more: "opMore", less: "opLess", olderThan: "opOlderThan", empty: "opEmpty" };
const DISPLAY_WORDS = { collection: "rendererCollection", table: "rendererTable", grid: "rendererGrid", carousel: "rendererCarousel", "image-gallery": "rendererImageGallery", "media-playlist": "rendererMediaPlaylist", list: "rendererList", content: "rendererContent", accordion: "rendererAccordion", tabs: "rendererTabs", timeline: "rendererTimeline", chart: "rendererChart", tree: "rendererTree", downloads: "rendererDownloads", number: "rendererNumber" };
// the fields most sources have; a field with another name keeps the words its source gave it
const FIELD_WORDS = { title: "fieldTitle", description: "description", tags: "fieldTags", created: "fieldCreated", updated: "fieldUpdated", image: "fieldImage", count: "fieldCount", parent: "fieldParent", author: "fieldAuthor" };
// the server leaves out what is off; the form says false, which is no change
const whole = (view) => ({ private: false, download: false, feed: false, group: "", visitorFilters: [], paging: false, ...structuredClone(view) });
const EDITED = ["title", "description", "source", "filters", "sort", "limit", "fields", "display", "search", "private", "download", "feed", "group", "visitorFilters", "paging"];

/**
 * `views-builder`
 * The views plugin's screen (spec/07 7.1a): every view the site can show, and a builder with a live preview for its own.
 * Views that come with a plugin open read-only and are copied to change them. It reaches the server only through
 * `pluginHost`.
 * @element views-builder
 */
export class ViewsBuilder extends I18NMixin(LitElement) {
  static get tag() {
    return "views-builder";
  }

  static get properties() {
    return {
      /** set by the page that hosts this screen, before it is added */
      pluginHost: { type: Object, attribute: false },
      _views: { state: true },
      _sources: { state: true },
      _displays: { state: true },
      _pluginDisplays: { state: true },
      _feedTypes: { state: true },
      _view: { state: true },
      _pages: { state: true },
      _results: { state: true },
      _error: { state: true },
      _busy: { state: true },
      _loading: { state: true },
      _confirm: { state: true },
    };
  }

  constructor() {
    super();
    this.pluginHost = null;
    this._views = [];
    this._sources = [];
    this._displays = [];
    this._pluginDisplays = [];
    this._feedTypes = [];
    this._view = null;
    this._pages = [];
    this._results = null;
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
      newView: "New",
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
      plugin: "Plugin",
      readOnly: "This view comes with {title} and is read-only. Make a copy to change it.",
      sourceOff: "The plugin this view reads from is off.",
      private: "Private",
      onlyEditors: "Only people who can edit this site see this",
      discardAsk: "Discard your unsaved changes?",
      discard: "Discard",
      keepEditing: "Keep editing",
      name: "Title",
      description: "Description",
      source: "Source",
      show: "Show",
      displayAs: "Display as",
      howMany: "How many",
      letSearch: "Let visitors search",
      exportCsv: "Export CSV",
      feed: "Public feed",
      fields: "Fields each record shows",
      filter: "Filter",
      add: "Add",
      remove: "Remove",
      field: "Field",
      condition: "Compare",
      value: "Value",
      sortBy: "Sort by",
      default: "Default",
      direction: "Direction",
      ascending: "Ascending",
      descending: "Descending",
      preview: "Preview",
      previewFailed: "Preview failed",
      opIs: "is",
      opIsNot: "is not",
      opContains: "contains",
      opAfter: "is after",
      opBefore: "is before",
      opLastDays: "in the last (days)",
      opMore: "is more than",
      opLess: "is less than",
      fieldTitle: "Title",
      fieldTags: "Tags",
      fieldCreated: "Created",
      fieldUpdated: "Updated",
      fieldImage: "Image",
      fieldCount: "Count",
      fieldParent: "Parent page",
      fieldAuthor: "Author",
      rendererCollection: "Collection",
      rendererTable: "Table",
      rendererGrid: "Grid",
      rendererCarousel: "Carousel",
      rendererImageGallery: "Image Gallery",
      rendererMediaPlaylist: "Media Playlist",
      rendererList: "List",
      rendererContent: "Content",
      rendererAccordion: "Accordion",
      rendererTabs: "Tabs",
      rendererTimeline: "Timeline",
      rendererChart: "Chart",
      rendererTree: "Tree",
      letFilter: "Let visitors filter by",
      letMore: "Show more",
      groupBy: "Group by",
      thisPage: "This page",
      none: "none",
      opOlderThan: "is older than (days)",
      opEmpty: "Not set",
      rendererDownloads: "Files",
      rendererNumber: "Number",
    };
    this.registerLocalization({
      context: this,
      localesPath: new URL("./locales", import.meta.url).href,
      locales: LOCALES,
    });
  }

  static get styles() {
    return [
      ...HaxUiAdminStyles,
      css`
        :host {
          display: block;
          container: views / inline-size;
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
        @container views (max-width: 720px) {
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
        simple-fields-field::part(label) {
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
        /* a page's worth of records must not push the form's buttons away */
        .stage {
          max-height: 70vh;
          overflow: auto;
        }
      `,
    ];
  }

  firstUpdated(changed) {
    if (super.firstUpdated) super.firstUpdated(changed);
    if (this.pluginHost) this._load();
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
    if (changed.has("_view") && !!changed.get("_view") !== !!this._view && this._moved) {
      this._moved = false;
      this._focus(this._view ? "h4" : ".bar button");
    }
    if (changed.has("_confirm") && this._confirm) this._focus(".confirm");
  }

  _focus(selector) {
    const el = this.renderRoot.querySelector(selector);
    if (el) el.focus();
  }

  // ---- the server ----
  async _load() {
    this._loading = true;
    try {
      const { views, sources, displays, pluginDisplays, feeds } = await this.pluginHost.call("viewsList");
      this._views = views;
      this._sources = sources;
      this._displays = displays;
      this._pluginDisplays = pluginDisplays;
      this._feedTypes = feeds;
      const wanted = (this.pluginHost.query || {}).view;
      const view = wanted && !this._view ? views.find((v) => v.uuid === wanted) : null;
      if (view) this._open(view, false);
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

  // ---- moving between the list and one view ----
  _source(id = this._view && this._view.source) {
    return this._sources.find((s) => s.id === id) || null;
  }

  _open(view, moved = true) {
    this._error = "";
    this._confirm = "";
    this._moved = moved;
    this._view = whole(view);
    this._pages = [];
    this._saved = this._shape();
    this._results = null;
    this.pluginHost.setQuery(view.uuid ? { view: view.uuid } : {});
    this._changed(0);
    if (view.uuid) this._usedOn(view.uuid);
  }

  async _usedOn(uuid) {
    try {
      const { pages } = await this.pluginHost.call("viewsGet", { params: { id: uuid } });
      if (this._view && this._view.uuid === uuid) this._pages = pages;
      return pages;
    } catch {
      return [];
    }
  }

  _new() {
    this._open({ title: "", description: "", source: "pages", filters: [], sort: "", limit: 25, fields: [], display: "list", search: false, private: false });
  }

  _close() {
    clearTimeout(this._timer);
    this._asked++;
    this._moved = true;
    this._view = null;
    this._error = "";
    this.pluginHost.setUnsaved(false);
    this.pluginHost.setQuery({});
  }

  /** What would be saved, to tell whether anything changed. */
  _shape() {
    return JSON.stringify(EDITED.map((k) => this._view[k]));
  }

  // ---- changing a view ----
  _set(values) {
    if (Object.entries(values).every(([k, v]) => JSON.stringify(v) === JSON.stringify(this._view[k]))) return;
    this._view = { ...this._view, ...values };
    this._changed();
  }

  /** Say whether there is something to save, and draw the preview again once the person pauses. */
  _changed(wait = 400) {
    this.pluginHost.setUnsaved(!this._view.shipped && this._shape() !== this._saved);
    clearTimeout(this._timer);
    this._timer = setTimeout(() => this._preview(), wait);
  }

  async _preview() {
    const asked = ++this._asked;
    // a filter still being written is left out until it has a value
    const body = { ...Object.fromEntries(EDITED.map((k) => [k, this._view[k]])), filters: this._view.filters.filter((f) => f.op === "empty" || String(f.value).trim() !== ""), page: this._pageHere() };
    let results;
    try {
      results = await this.pluginHost.call("viewsPreview", { body });
    } catch (e) {
      results = { failed: e.message };
    }
    if (asked === this._asked) this._results = results;
  }

  _changeSource(source) {
    if (!source || source === this._view.source) return;
    const next = this._source(source);
    const own = this._pluginDisplay(this._view.display);
    // a plugin's display stays only where it has the fields it needs
    this._set({ source, filters: [], sort: "", fields: [], group: "", visitorFilters: [], ...(own && next && !this._feeds(own, next.fields) ? { display: "list" } : {}) });
  }

  _pluginDisplay(id) {
    return this._pluginDisplays.find((d) => d.id === id) || null;
  }

  /** Whether these fields have every type a plugin's display needs. */
  _feeds(display, fields) {
    return display.needs.every((type) => fields.some((f) => f.type === type && f.show !== false));
  }

  _displayName(id) {
    const own = this._pluginDisplay(id);
    return own ? own.title : this._word(DISPLAY_WORDS, id);
  }

  /** Core's displays, then plugins' that this source can feed; one that is gone stays chosen until another is. */
  _displayOptions() {
    const ids = [...this._displays, ...this._pluginDisplays.filter((d) => this._feeds(d, this._fields())).map((d) => d.id)];
    if (!ids.includes(this._view.display)) ids.push(this._view.display);
    return ids.map((id) => ({ value: id, text: this._displayName(id) }));
  }

  _toggleField(name, on) {
    const all = this._shownFields().map((f) => f.name);
    // every field, but the ones a source has as extras
    const usual = this._shownFields().filter((f) => !f.extra).map((f) => f.name);
    const now = this._view.fields.length ? this._view.fields : usual;
    if (now.includes(name) === on) return;
    const next = on ? all.filter((n) => n === name || now.includes(n)) : now.filter((n) => n !== name);
    // nothing chosen means every field, so none at all is the title alone
    this._set({ fields: next.join() === usual.join() ? [] : next.length ? next : ["title"] });
  }

  /** The source's fields this view can use: some are only for private views. */
  _fields() {
    const source = this._source();
    return source ? source.fields.filter((f) => !f.private || source.private || this._view.private) : [];
  }

  _shownFields() {
    return this._fields().filter((f) => f.show !== false && f.type !== "link");
  }

  /** Turned public, a view lets go of what only a private one may use. */
  _setPrivate(on) {
    if (on) return this._set({ private: true, feed: false });
    const kept = this._source() ? this._source().fields.filter((f) => f.private).map((f) => f.name) : [];
    const { filters, fields, sort, group, visitorFilters } = this._view;
    const next = fields.filter((f) => !kept.includes(f));
    this._set({ private: false, filters: filters.filter((f) => !kept.includes(f.field)), fields: fields.length && !next.length ? ["title"] : next, sort: kept.includes(sort.replace(/^-/, "")) ? "" : sort, group: kept.includes(group) ? "" : group, visitorFilters: visitorFilters.filter((f) => !kept.includes(f)) });
  }

  /** Whether what it shows depends on the page it is on: it can't be a feed. */
  _isHere() {
    return this._view.filters.some((f) => f.value === THIS_PAGE);
  }

  /** The page behind this screen, which the preview of such a view is for. */
  _pageHere() {
    const cms = globalThis.HAXCMS && globalThis.HAXCMS.requestAvailability();
    return (cms && cms.store && cms.store.activeId) || "";
  }

  _toggleChoice(name, on) {
    const now = this._view.visitorFilters;
    if (now.includes(name) !== on) this._set({ visitorFilters: on ? [...now, name] : now.filter((n) => n !== name) });
  }

  _changeRule(at, values) {
    this._set({ filters: this._view.filters.map((f, i) => (i === at ? { ...f, ...values } : f)) });
  }

  _addRule() {
    const field = this._fields().find((f) => OPS[f.type]);
    this._set({ filters: [...this._view.filters, { field: field.name, op: OPS[field.type][0], value: "" }] });
  }

  _save() {
    return this._do(async () => {
      const id = this._view.uuid;
      const body = Object.fromEntries(EDITED.map((k) => [k, this._view[k]]));
      const { view } = id ? await this.pluginHost.call("viewsUpdate", { params: { id }, body }) : await this.pluginHost.call("viewsCreate", { body });
      this._view = whole(view);
      this._saved = this._shape();
      this.pluginHost.setUnsaved(false);
      this.pluginHost.setQuery({ view: view.uuid });
      this.pluginHost.notify(this.t.saved, "success");
      await this._load();
    });
  }

  _copy(view) {
    return this._do(async () => {
      const made = await this.pluginHost.call("viewsCopy", { params: { id: view.uuid }, body: { title: fill(this.t.copyTitle, { title: view.title }) } });
      await this._load();
      this._open(made.view);
    });
  }

  async _askDelete(view) {
    this._pages = await this._usedOn(view.uuid);
    this._confirm = view.uuid;
  }

  _delete(view) {
    return this._do(async () => {
      await this.pluginHost.call("viewsDelete", { params: { id: view.uuid } });
      this._confirm = "";
      this.pluginHost.notify(fill(this.t.deleted, { title: view.title }), "success");
      await this._load();
      await this.updateComplete;
      this._focus(".bar button");
    });
  }

  // ---- putting a view on a page ----
  _leave() {
    globalThis.dispatchEvent(new CustomEvent("simple-modal-hide", { bubbles: true, composed: true, cancelable: true, detail: {} }));
  }

  /** Open the page for editing with the view in it. Nothing is saved until the person saves the page. */
  async _embed(view) {
    const cms = globalThis.HAXCMS && globalThis.HAXCMS.requestAvailability();
    const hax = globalThis.HaxStore && globalThis.HaxStore.requestAvailability();
    if (!cms || !hax) return;
    this._leave();
    cms.store.editMode = true;
    // the page's editor is ready once it holds the page
    for (let i = 0; i < 50 && !(hax.editMode && hax.activeHaxBody && hax.activeHaxBody.children.length); i++) await new Promise((r) => setTimeout(r, 100));
    if (hax.activeHaxBody) hax.activeHaxBody.haxInsert("site-view", "", { view: view.uuid }, null);
  }

  /** Ask for a title the way every new page does, then make the page with the view on it. The screen stays until there is a page, so backing out returns to it. */
  _createPage(view) {
    const merlin = globalThis.SuperDaemonManager && globalThis.SuperDaemonManager.requestAvailability();
    if (!merlin) return;
    globalThis.removeEventListener("haxcms-create-node", this._leave);
    globalThis.addEventListener("haxcms-create-node", this._leave, { once: true });
    merlin.waveWand([null, "CMS", { type: "sibling", templateContent: `<site-view view="${view.uuid}"></site-view>` }, "create-page", "create-page", "", this.t.typePageTitle], null, null);
  }

  // ---- drawing ----
  _word(words, key, otherwise) {
    return this.t[words[key]] || otherwise || key;
  }

  _button(icon, label, run, { kind = "", name = "", disabled = false } = {}) {
    return html`<button type="button" class="hax-ui-btn ${kind}" aria-label="${name ? `${label}: ${name}` : nothing}" ?disabled="${disabled || this._busy}" @click="${run}"><simple-icon-lite icon="${icon}" aria-hidden="true"></simple-icon-lite>${label}</button>`;
  }

  /** One field with its label above it, or beside a checkbox. The field's own label is what assistive tech reads. */
  _field(type, label, value, change, more = {}) {
    const check = type === "checkbox";
    const off = !!this._view.shipped;
    return html`<div class="field ${check ? "check" : ""} ${more.wide ? "wide" : ""}">
      <span class="label" aria-hidden="true" @click="${check && !off ? () => change(!value) : nothing}">${label}</span>
      <simple-fields-field
        class="hax-ui-simple-field ${check ? "" : "compact"}"
        type="${type}"
        label="${label}"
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

  /** Everything the view matches, as a file. */
  _download(view) {
    return this._do(async () => {
      const { name, type, content } = await this.pluginHost.call("viewsDownload", { params: { id: view.uuid } });
      // the mark a spreadsheet needs to read accents
      const url = URL.createObjectURL(new Blob(["\ufeff", content], { type }));
      const link = Object.assign(globalThis.document.createElement("a"), { href: url, download: name });
      link.click();
      setTimeout(() => URL.revokeObjectURL(url), 10000);
    });
  }

  _actions(view) {
    return html`
      ${view.download && view.available !== false ? this._button("icons:file-download", this.t.exportCsv, () => this._download(view), { name: view.title }) : nothing}
      ${this._button("hax:embed", this.t.embed, () => this._embed(view), { name: view.title })}
      ${this._button(HaxUiAdminIcons.add, this.t.createPage, () => this._createPage(view), { name: view.title })}
      ${this._button(HaxUiAdminIcons.copy, this.t.makeCopy, () => this._copy(view), { name: view.title })}
    `;
  }

  _renderRow(view) {
    const source = this._source(view.source);
    return html`<li>
      <div class="what">
        <strong>${view.title}</strong>
        <span class="muted">${source ? `${source.title} · ` : ""}${this._displayName(view.display)}${view.available ? "" : html` · ${this.t.sourceOff}`}</span>
      </div>
      ${view.private ? html`<span class="hax-ui-pill" data-tone="muted"><simple-icon-lite icon="icons:lock" aria-hidden="true"></simple-icon-lite>${this.t.private}</span>` : nothing}
      ${view.shipped ? html`<span class="hax-ui-pill" data-tone="muted">${this.t.plugin}: ${view.shipped.title}</span>` : nothing}
      <div class="actions">
        ${view.shipped
          ? this._button(HaxUiAdminIcons.preview, this.t.open, () => this._open(view), { name: view.title })
          : this._button(HaxUiAdminIcons.edit, this.t.edit, () => this._open(view), { name: view.title })}
        ${this._actions(view)}
        ${view.shipped ? nothing : this._button(HaxUiAdminIcons.delete, this.t.delete, () => this._askDelete(view), { kind: "danger", name: view.title })}
      </div>
      ${this._confirm === view.uuid
        ? html`<div class="confirm" role="alertdialog" tabindex="-1" aria-labelledby="ask">
            <p id="ask">${fill(this.t.confirmDelete, { label: view.title })} ${this._pages.length ? fill(this.t.usedOn, { pages: this._pages.map((p) => p.title).join(", ") }) : ""}</p>
            <div class="actions">
              ${this._button(HaxUiAdminIcons.delete, this.t.delete, () => this._delete(view), { kind: "danger-fill" })}
              ${this._button("icons:close", this.t.cancel, () => { this._confirm = ""; })}
            </div>
          </div>`
        : nothing}
    </li>`;
  }

  _renderList() {
    return html`
      <div class="bar">
        ${this._button(HaxUiAdminIcons.add, this.t.newView, () => this._new(), { kind: "primary", disabled: !this._sources.length })}
      </div>
      ${this._loading && !this._views.length ? html`<p role="status">${this.t.loading}</p>` : html`<ul>${this._views.map((v) => this._renderRow(v))}</ul>`}
    `;
  }

  _renderRule(rule, at, fields) {
    const type = (fields.find((f) => f.name === rule.field) || {}).type;
    const pages = type === "page" ? this._pageOptions() : [];
    const here = rule.value === THIS_PAGE;
    const kind = { date: DAYS.includes(rule.op) ? "number" : "date", number: "number", page: "select" }[type] || "text";
    return html`<div class="rule" role="group" aria-label="${this.t.filter} ${at + 1}">
      ${this._field("select", this.t.field, rule.field, (field) => {
        const next = fields.find((f) => f.name === field);
        if (next && field !== rule.field) this._changeRule(at, { field, op: OPS[next.type][0], value: "" });
      }, { options: fields.map((f) => ({ value: f.name, text: this._word(FIELD_WORDS, f.name, f.title) })) })}
      ${this._field("select", this.t.condition, rule.op, (op) => {
        if (op && op !== rule.op) this._changeRule(at, { op, value: op === "empty" || DAYS.includes(op) !== DAYS.includes(rule.op) ? "" : rule.value });
      }, { options: (OPS[type] || []).map((op) => ({ value: op, text: this._word(OP_WORDS, op) })) })}
      ${rule.op === "empty" || (type === "tags" && here) ? nothing : this._field(kind, this.t.value, rule.value, (value) => this._changeRule(at, { value: String(value ?? "") }), { wide: true, required: true, options: pages })}
      ${type === "tags" && rule.op !== "empty" ? html`<div class="wide">${this._field("checkbox", this.t.thisPage, here, (on) => (on === true) !== here && this._changeRule(at, { value: on === true ? THIS_PAGE : "" }))}</div>` : nothing}
      ${this._view.shipped ? nothing : this._button("icons:close", this.t.remove, () => this._set({ filters: this._view.filters.filter((_, i) => i !== at) }), { kind: "ghost", name: `${this.t.filter} ${at + 1}` })}
    </div>`;
  }

  /** The site's pages, for a filter that names one. */
  _pageOptions() {
    const cms = globalThis.HAXCMS && globalThis.HAXCMS.requestAvailability();
    const items = cms && cms.store && typeof cms.store.getManifestItems === "function" ? cms.store.getManifestItems(true) || [] : [];
    return [{ value: "", text: "" }, { value: THIS_PAGE, text: this.t.thisPage }, ...items.map((p) => ({ value: p.id, text: p.title }))];
  }

  _renderView() {
    const view = this._view;
    const source = this._source();
    const fields = this._fields();
    const sort = view.sort.replace(/^-/, "");
    const down = view.sort.startsWith("-");
    // a plugin's calendar takes every record, and neither it nor a tree can be grouped
    const { whole: all = false } = this._pluginDisplay(view.display) || {};
    const ordered = view.display.includes(".") || view.display === "tree";
    const choices = fields.filter((f) => ["text", "tags"].includes(f.type) && f.name !== "title");
    const unsaved = !view.uuid || this._shape() !== this._saved;
    return html`
      <div class="bar">
        ${this._button(HaxUiAdminIcons.back, this.t.back, () => this._back())}
        <h4 tabindex="-1">${view.title || this.t.untitled}</h4>
        <div class="actions">
          ${view.uuid && !unsaved ? this._actions(view) : nothing}
          ${view.shipped ? nothing : this._button("icons:save", this.t.save, () => this._save(), { kind: "primary", disabled: !unsaved || !view.title.trim() })}
        </div>
      </div>
      ${this._confirm === "leave"
        ? html`<div class="confirm" role="alertdialog" tabindex="-1" aria-labelledby="ask">
            <p id="ask">${this.t.discardAsk}</p>
            <div class="actions">
              ${this._button(HaxUiAdminIcons.delete, this.t.discard, () => this._back(), { kind: "danger-fill" })}
              ${this._button("icons:close", this.t.keepEditing, () => { this._confirm = ""; })}
            </div>
          </div>`
        : nothing}
      ${view.shipped ? html`<p class="notice">${fill(this.t.readOnly, { title: view.shipped.title })}</p>` : nothing}
      ${source ? nothing : html`<p class="notice error">${this.t.sourceOff}</p>`}
      <div class="work">
        <div class="form">
          ${this._field("text", this.t.name, view.title, (title) => this._set({ title: title || "" }), { required: true })}
          ${this._field("text", this.t.description, view.description, (description) => this._set({ description: description || "" }))}
          ${this._field("select", this.t.source, view.source, (v) => this._changeSource(v), { options: this._sources.map((s) => ({ value: s.id, text: s.title })) })}
          <div class="group" role="group" aria-labelledby="show">
            <h5 id="show">${this.t.show}</h5>
            ${this._field("select", this.t.displayAs, view.display, (display) => display && this._set({ display }), { options: this._displayOptions() })}
            ${all ? nothing : this._field("number", this.t.howMany, view.limit, (limit) => limit && this._set({ limit: Number(limit) }), { min: 1, max: 200 })}
            ${ordered ? nothing : this._field("select", this.t.groupBy, view.group, (group) => this._set({ group: group || "" }), { options: [{ value: "", text: this.t.none }, ...fields.filter((f) => ["text", "tags", "date"].includes(f.type) && f.name !== "title").map((f) => ({ value: f.name, text: this._word(FIELD_WORDS, f.name, f.title) }))] })}
            ${this._field("checkbox", this.t.letSearch, view.search, (search) => this._set({ search: search === true }))}
            ${all ? nothing : this._field("checkbox", this.t.letMore, view.paging === true, (on) => this._set({ paging: on === true }))}
            ${this._field("checkbox", this.t.exportCsv, view.download === true, (on) => this._set({ download: on === true }))}
            ${source && source.private ? html`<p class="muted">${this.t.onlyEditors}</p>` : this._field("checkbox", this.t.onlyEditors, view.private === true, (on) => this._setPrivate(on === true))}
            ${this._renderFeed(view, source)}
            <div role="group" aria-label="${this.t.fields}">
              <p class="muted">${this.t.fields}</p>
              <div class="checks">
                ${this._shownFields().filter((f) => f.name !== "title").map((f) => this._field("checkbox", this._word(FIELD_WORDS, f.name, f.title), view.fields.length ? view.fields.includes(f.name) : !f.extra, (on) => this._toggleField(f.name, on === true)))}
              </div>
            </div>
            ${choices.length
              ? html`<div role="group" aria-label="${this.t.letFilter}">
                  <p class="muted">${this.t.letFilter}</p>
                  <div class="checks">
                    ${choices.filter((f) => view.visitorFilters.length < MAX_CHOICES || view.visitorFilters.includes(f.name)).map((f) => this._field("checkbox", this._word(FIELD_WORDS, f.name, f.title), view.visitorFilters.includes(f.name), (on) => this._toggleChoice(f.name, on === true)))}
                  </div>
                </div>`
              : nothing}
          </div>
          <div class="group" role="group" aria-labelledby="filter">
            <div class="head">
              <h5 id="filter">${this.t.filter}</h5>
              ${view.shipped || !source ? nothing : this._button(HaxUiAdminIcons.add, this.t.add, () => this._addRule(), { name: this.t.filter })}
            </div>
            ${view.filters.map((rule, at) => this._renderRule(rule, at, fields.filter((f) => OPS[f.type])))}
          </div>
          <div class="group">
            ${this._field("select", this.t.sortBy, sort, (by) => this._set({ sort: by ? `${down ? "-" : ""}${by}` : "" }), { options: [{ value: "", text: this.t.default }, ...fields.filter((f) => ["text", "date", "number"].includes(f.type)).map((f) => ({ value: f.name, text: this._word(FIELD_WORDS, f.name, f.title) }))] })}
            ${sort ? this._field("select", this.t.direction, down ? "-" : "+", (way) => way && this._set({ sort: `${way === "-" ? "-" : ""}${sort}` }), { options: [{ value: "+", text: this.t.ascending }, { value: "-", text: this.t.descending }] }) : nothing}
          </div>
        </div>
        <section class="preview" aria-labelledby="preview">
          <h5 id="preview">${this.t.preview}</h5>
          ${!this._results
            ? html`<p role="status">${this.t.loading}</p>`
            : this._results.failed
              ? html`<p role="status"><strong>${this.t.previewFailed}</strong> ${this._results.failed}</p>`
              : html`<div class="stage" tabindex="0" role="group" aria-labelledby="preview"><site-view .preview="${this._results}"></site-view></div>`}
        </section>
      </div>
    `;
  }

  /** Whether anyone can read the view as a feed, and where once that is saved. A private one can't be. */
  _renderFeed(view, source) {
    if (view.private || (source && source.private) || this._isHere()) return nothing;
    const types = this._feedTypes.map((type) => type.toUpperCase()).join(", ");
    const at = (type) => new URL(`views-${view.uuid}.${type === "rss" ? "xml" : type}`, globalThis.document.baseURI).href;
    const saved = view.feed === true && view.uuid && JSON.parse(this._saved)[EDITED.indexOf("feed")] === true;
    return html`${this._field("checkbox", `${this.t.feed} (${types})`, view.feed === true, (on) => this._set({ feed: on === true }))}
      ${saved ? html`<div class="actions" role="group" aria-label="${this.t.feed}">${this._feedTypes.map((type) => html`<a class="hax-ui-btn" href="${at(type)}" target="_blank" rel="noopener"><simple-icon-lite icon="icons:link" aria-hidden="true"></simple-icon-lite>${type.toUpperCase()}</a>`)}</div>` : nothing}`;
  }

  /** Back to the list; with something unsaved, only once the person says so. */
  _back() {
    if (!this._view.shipped && this._shape() !== this._saved && this._confirm !== "leave") {
      this._confirm = "leave";
      return;
    }
    this._confirm = "";
    this._close();
  }

  render() {
    return html`
      ${this._error ? html`<p class="notice error" role="alert">${this._error}</p>` : nothing}
      ${this._view ? this._renderView() : this._renderList()}
    `;
  }
}

globalThis.customElements.define(ViewsBuilder.tag, ViewsBuilder);
