/**
 * Copyright 2026 The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 */
import { LOCALES } from "./words.js";

// The site's own copies of these modules, so the player shares one Lit and one design system with the page. A site has
// no import map for a plugin's file, so they are loaded from where the site loads its elements: its CDN setting
// (__appCDN, "./" for a site that carries its own build), or WCGlobalBasePath where a page sets that.
const MODULES = globalThis.WCGlobalBasePath || (globalThis.__appCDN ? `${globalThis.__appCDN}build/es6/node_modules/` : "/node_modules/");
const lib = (path) => import(new URL(MODULES + path, globalThis.document.baseURI).href);
const [
  { LitElement, html, css, nothing },
  { DDDSuper },
  { DDDBlockStyles, renderDDDBlockHeader, celebrateDDDCompletion },
  { DDDAccentStyles },
  { I18NMixin },
  { activityId, buildStatement, XAPI_ACTIVITY_TYPES, XAPI_EXTENSIONS },
  { UserScaffoldInstance },
] = await Promise.all([
  lib("lit/index.js"),
  lib("@haxtheweb/d-d-d/d-d-d.js"),
  lib("@haxtheweb/d-d-d/lib/DDDBlock.js"),
  lib("@haxtheweb/d-d-d/lib/DDDAccent.js"),
  lib("@haxtheweb/i18n-manager/lib/I18NMixin.js"),
  lib("@haxtheweb/user-action/lib/xapi.js"),
  lib("@haxtheweb/user-scaffold/user-scaffold.js"),
  lib("@haxtheweb/simple-icon/lib/simple-icon-lite.js"),
  lib("@haxtheweb/simple-icon/lib/simple-icons.js"),
]);

const SHAPES = ["wide", "classic", "tall"];
const ID = /^[0-9a-f]{12}$/;
// what a course's frame may do. Never allow-same-origin: the course would then be this site, signed in as the visitor.
const SANDBOX = "allow-scripts allow-forms allow-modals allow-popups allow-downloads";
const MARK = "hax-scorm:"; // how the frame's name starts (data/hax-scorm-api.js)
// longest state kept, in characters: browser storage is shared with everything else the site keeps
const MAX_STATE = 1500000;

/**
 * Where the site keeps its packages, worked out from this module's own address. On a live site core serves them in an
 * origin of their own; a static copy has only the files, and its frame's sandbox does the same.
 */
export function packagesAt(module) {
  const live = /^(.*\/x\/api\/v1\/plugins\/scorm\/)assets\/[^/]+$/.exec(module.split(/[?#]/)[0]);
  if (live) return `${live[1]}unpacked/`;
  const copy = /^(.*\/files\/haxcms-managed\/)plugins\/scorm\/[^/]+$/.exec(module.split(/[?#]/)[0]);
  return copy ? `${copy[1]}packages/scorm/` : new URL("files/haxcms-managed/packages/scorm/", globalThis.document.baseURI).href;
}

/**
 * `scorm-player`
 * `Plays one SCORM package and keeps the learner's place and result in this browser.`
 *
 * The course runs in a sandboxed frame, in an origin of its own. It gets the SCORM API from hax-scorm-api.js, which
 * the plugin put in every page of the package, and that posts what the course says to this element. Nothing loads
 * until the learner presses Start.
 *
 * What the course keeps (its place, answers, score) is in the user scaffold's long-term memory under the package's id
 * and a hash of its manifest, so a new version of a course never resumes from an older one's data. To the page it is
 * one activity: attempted when it starts, completed with success and score when it is done.
 *
 * ```html
 * <scorm-player course="a26b58a72cbb" heading="Fume hoods and you"></scorm-player>
 * ```
 *
 * @fires user-engagement - bubbling, composed; detail carries the xAPI statement (attempted, then completed)
 * @element scorm-player
 */
export class ScormPlayer extends DDDSuper(I18NMixin(LitElement)) {
  static get tag() {
    return "scorm-player";
  }

  constructor() {
    super();
    this.typeof = "oer:Activity";
    this.course = "";
    this.heading = "";
    this.shape = "wide";
    this.accentColor = null;
    this._about = null; // hax-scorm.json of the package
    this._state = null; // { cmi, phase, outcome } as last kept
    this._playing = false;
    this._problem = "";
    this._loading = false;
    this._asking = false;
    this._full = false;
    this._haxstate = false;
    this._boot = ""; // the frame's name
    this._told = ""; // the outcome last announced
    this._read = 0;
    this._listeners = null;
    this.t = {
      ...(this.t || {}),
      course: "Course",
      start: "Start",
      resume: "Resume",
      startOver: "Start over",
      fullScreen: "Full screen",
      exitFullScreen: "Exit full screen",
      startOverAsk: "Start over? Your place and result in this course will be erased.",
      erase: "Erase and start over",
      keep: "Keep my place",
      notStarted: "Not started",
      inProgress: "In progress",
      completed: "Completed",
      passed: "Passed",
      failed: "Not passed",
      score: "Score: {score}",
      loading: "Loading the course",
      unavailable: "This course is not available.",
      cannotRun: "This web server does not let courses run. The course can be played where this site is hosted by HAXcms.",
      noCourse: "No course chosen yet. Open Merlin and choose Add SCORM course.",
      editing: "The course plays when you are done editing.",
    };
    this.registerLocalization({
      context: this,
      localesPath: new URL("./locales", import.meta.url).href,
      locales: LOCALES,
    });
  }

  static get properties() {
    return {
      ...super.properties,
      /** OER Schema type. Reflected so it is also in server rendered HTML. */
      typeof: { type: String, reflect: true },
      /** Id of a package the SCORM plugin added to this site. */
      course: { type: String, reflect: true },
      /** Title shown above the course; the package's own when empty. */
      heading: { type: String },
      /** "wide" (16:9), "classic" (4:3) or "tall". */
      shape: { type: String, reflect: true },
      /** Optional accent for the chip and the Start button (DDDAccent.js). */
      accentColor: { type: String, attribute: "accent-color", reflect: true },
      _about: { state: true },
      _state: { state: true },
      _playing: { state: true },
      _problem: { state: true },
      _loading: { state: true },
      _asking: { state: true },
      _full: { state: true },
      _haxstate: { state: true },
    };
  }

  static get styles() {
    return [
      super.styles,
      DDDBlockStyles,
      DDDAccentStyles,
      css`
        :host {
          display: block;
          margin: var(--ddd-stack-gap, var(--ddd-spacing-4)) 0;
          font-family: var(--ddd-font-primary);
          line-height: var(--ddd-lh-150);
          color: light-dark(var(--ddd-theme-default-coalyGray), var(--ddd-theme-default-white));
          --scorm-player-button: var(--ddd-accent-color, var(--ddd-palette-accent, light-dark(var(--ddd-theme-default-nittanyNavy), var(--ddd-theme-default-linkLight))));
          --scorm-player-button-ink: var(--ddd-accent-color-ink, var(--ddd-palette-accent-ink, light-dark(var(--ddd-theme-default-white), var(--ddd-theme-default-potentialMidnight))));
        }
        :host([hidden]) {
          display: none;
        }
        :host([accent-color]) .ddd-block {
          --ddd-block-chip-background: var(--ddd-accent-color);
          --ddd-block-chip-color: var(--ddd-accent-color-ink);
        }
        .ddd-block {
          container-type: inline-size;
          --ddd-block-background: light-dark(var(--ddd-theme-default-white), var(--ddd-theme-default-coalyGray));
        }
        .stage {
          position: relative;
          display: grid;
          place-items: center;
          box-sizing: border-box;
          aspect-ratio: 16 / 9;
          min-height: 360px;
          width: 100%;
          background-color: light-dark(var(--ddd-theme-default-limestoneMaxLight), var(--ddd-theme-default-potentialMidnight));
        }
        :host([shape="classic"]) .stage {
          aspect-ratio: 4 / 3;
        }
        :host([shape="tall"]) .stage {
          aspect-ratio: auto;
          height: min(80vh, 900px);
        }
        @container (max-width: 600px) {
          .stage,
          :host([shape]) .stage {
            aspect-ratio: auto;
            height: 70vh;
          }
          .stage:has(.cover),
          :host([shape]) .stage:has(.cover) {
            height: auto;
            min-height: 240px;
          }
        }
        iframe {
          position: absolute;
          inset: 0;
          display: block;
          width: 100%;
          height: 100%;
          border: 0;
          /* a course paints its own background, or expects the browser's white */
          background-color: var(--ddd-theme-default-white);
          color-scheme: light;
        }
        .cover {
          display: grid;
          justify-items: center;
          gap: var(--ddd-spacing-4);
          padding: var(--ddd-spacing-6);
          max-width: 60ch;
          text-align: center;
        }
        .cover p {
          margin: 0;
          font-size: var(--ddd-font-size-3xs);
        }
        .go {
          display: inline-flex;
          align-items: center;
          gap: var(--ddd-spacing-2);
          min-height: var(--ddd-control-height-md, 48px);
          margin: 0;
          padding: 0 var(--ddd-spacing-6);
          border: var(--ddd-border-sm);
          border-color: var(--scorm-player-button);
          border-radius: var(--ddd-radius-sm);
          background-color: var(--scorm-player-button);
          color: var(--scorm-player-button-ink);
          font-family: var(--ddd-font-navigation);
          font-size: var(--ddd-font-size-3xs);
          font-weight: var(--ddd-font-weight-bold);
          cursor: pointer;
          --simple-icon-color: currentColor;
          --simple-icon-width: var(--ddd-icon-3xs);
          --simple-icon-height: var(--ddd-icon-3xs);
        }
        .go.plain {
          background-color: transparent;
          color: var(--scorm-player-button);
        }
        .go:hover {
          text-decoration: underline;
        }
        .go:focus-visible {
          outline: var(--ddd-focus-ring);
          outline-offset: var(--ddd-focus-offset);
        }
        .choice {
          display: flex;
          flex-wrap: wrap;
          justify-content: center;
          gap: var(--ddd-spacing-3);
        }
        .ddd-block-footer {
          padding-inline: var(--ddd-surface-padding, var(--ddd-spacing-4));
          border-top: var(--ddd-border-xs);
          border-color: light-dark(var(--ddd-theme-default-limestoneLight), var(--ddd-theme-default-slateGray));
          font-size: var(--ddd-font-size-4xs);
        }
        .status {
          margin: 0;
          font-weight: var(--ddd-font-weight-medium);
        }
        @container (max-width: 480px) {
          .ddd-block-header {
            flex-wrap: wrap;
          }
        }
        .ddd-block:fullscreen {
          display: flex;
          flex-direction: column;
          border-radius: 0;
        }
        .ddd-block:fullscreen .ddd-block-body {
          flex: 1 1 auto;
          min-height: 0;
        }
        .ddd-block:fullscreen .stage {
          aspect-ratio: auto;
          height: 100%;
          min-height: 0;
        }
      `,
    ];
  }

  // ---- what is kept, and where ----
  get _key() {
    return this._about ? `scormCourse:${this._about.id}:${this._about.hash}` : "";
  }
  _recall() {
    const kept = this._key ? UserScaffoldInstance.readMemory(this._key) : null;
    this._state = kept && typeof kept === "object" && kept.cmi && typeof kept.cmi === "object" ? kept : null;
    this._told = this._state && this._state.outcome && this._state.outcome.complete ? JSON.stringify(this._state.outcome) : "";
  }
  _keep(state) {
    this._state = state;
    if (this._key && JSON.stringify(state).length <= MAX_STATE) {
      UserScaffoldInstance.writeMemory(this._key, state, "long");
    }
  }
  _forget() {
    if (this._key) UserScaffoldInstance.deleteMemory(this._key, "long");
    this._state = null;
    this._told = "";
  }

  // ---- lifecycle ----
  connectedCallback() {
    super.connectedCallback();
    this._listeners = new AbortController();
    const { signal } = this._listeners;
    globalThis.addEventListener("message", (e) => this._heard(e), { signal });
    globalThis.document.addEventListener("fullscreenchange", () => this._fullChanged(), { signal });
    // the learner cleared their progress on this site
    globalThis.addEventListener("learner-progress-cleared", () => { this._forget(); this._playing = false; }, { signal });
  }
  disconnectedCallback() {
    if (this._listeners) this._listeners.abort();
    this._listeners = null;
    this._playing = false;
    super.disconnectedCallback();
  }
  willUpdate(changed) {
    if (super.willUpdate) super.willUpdate(changed);
    if (changed.has("shape") && !SHAPES.includes(this.shape)) this.shape = "wide";
  }
  updated(changed) {
    if (super.updated) super.updated(changed);
    if (changed.has("course")) this._load();
  }
  async _load() {
    const turn = ++this._read;
    this._about = null;
    this._state = null;
    this._playing = false;
    this._problem = "";
    this._loading = false;
    if (!ID.test(this.course || "")) {
      if (this.course) this._problem = "unavailable";
      return;
    }
    this._loading = true;
    let about = null;
    try {
      const res = await fetch(`${this._base}hax-scorm.json`);
      if (res.ok) about = await res.json();
    } catch {
      // off line, or not there
    }
    if (turn !== this._read) return;
    this._loading = false;
    if (about && about.id === this.course && typeof about.launch === "string") {
      this._about = about;
      this._recall();
    } else {
      this._problem = "unavailable";
    }
  }
  get _base() {
    return `${packagesAt(import.meta.url)}${this.course}/`;
  }

  // ---- playing ----
  get _frameSrc() {
    const path = this._about.launch.split("/").map(encodeURIComponent).join("/");
    const query = String(this._about.query || "");
    return `${this._base}${path}${/^[?#]/.test(query) ? query : ""}`;
  }
  // a static host that sends every page as a download, or with scripts off, cannot play it: say so, download nothing
  async _canRun() {
    try {
      const res = await fetch(this._frameSrc, { method: "HEAD" });
      if (!res.ok) return res.status === 405 || res.status === 501 ? "" : "unavailable";
      const csp = res.headers.get("content-security-policy") || "";
      const blocked = csp.split(/[;,]/).some((d) => /^\s*sandbox\b/i.test(d) && !/allow-scripts/i.test(d));
      return blocked || /^\s*attachment/i.test(res.headers.get("content-disposition") || "") ? "cannotRun" : "";
    } catch {
      return "unavailable";
    }
  }
  async start() {
    if (!this._about || this._playing || this._haxstate) return;
    this._asking = false;
    const problem = await this._canRun();
    if (problem || !this.isConnected) {
      this._problem = problem;
      return;
    }
    // what the course finds before its first script runs (data/hax-scorm-api.js). A browser takes a frame's name only
    // as the frame is made, so it is drawn with it, and stays the same while the course plays.
    this._boot = MARK + JSON.stringify({ version: this._about.version, mastery: this._about.mastery || "", launchData: this._about.launchData || "", cmi: (this._state && this._state.cmi) || {} });
    this._playing = true;
    await this.updateComplete;
    if (this._frame) this._frame.focus();
  }
  get _frame() {
    return this.shadowRoot.querySelector("iframe");
  }
  _heard(e) {
    const frame = this._playing ? this._frame : null;
    // only this element's own course is listened to, and only plain values are taken from it
    if (!frame || e.source !== frame.contentWindow || !e.data || typeof e.data.haxScorm !== "string") return;
    const event = e.data.haxScorm;
    if (event === "ready") return;
    const cmi = {};
    for (const [k, v] of Object.entries(e.data.cmi || {})) if (/^(cmi|adl)\.[\w.]+$/.test(k) && typeof v === "string") cmi[k] = v;
    const said = e.data.outcome || {};
    const n = (v) => (typeof v === "number" && Number.isFinite(v) ? v : null);
    const outcome = {
      complete: said.complete === true,
      success: typeof said.success === "boolean" ? said.success : null,
      score: said.score && typeof said.score === "object" ? { raw: n(said.score.raw), min: n(said.score.min), max: n(said.score.max), scaled: n(said.score.scaled) } : null,
    };
    const first = !this._state;
    this._keep({ cmi, outcome, ended: e.data.phase === "ended" });
    if (event === "start" && first) this._announce("attempted", outcome);
    this._tellWhenDone(outcome);
  }
  // done is said once, and again only when the result changed (a better score on a second try)
  async _tellWhenDone(outcome) {
    const now = JSON.stringify(outcome);
    if (!outcome.complete || now === this._told) return;
    const again = this._told !== "";
    this._told = now;
    this._announce("completed", outcome);
    await this.updateComplete;
    if (!again) celebrateDDDCompletion(this.shadowRoot.querySelector(".ddd-block-chip"));
  }
  _announce(verb, outcome) {
    const name = this._title;
    const id = activityId(this, this.xapiFingerprint());
    const result = { completion: verb === "completed" };
    if (verb === "completed" && outcome.success !== null) result.success = outcome.success;
    const score = verb === "completed" ? this._scoreOf(outcome) : null;
    if (score) result.score = score;
    const detail = {
      activityDisplay: verb,
      objectName: name,
      resultCompletion: result.completion,
      statement: buildStatement({
        verb,
        object: { id, name, type: XAPI_ACTIVITY_TYPES.lesson },
        result,
        context: { extensions: { [XAPI_EXTENSIONS.element]: ScormPlayer.tag } },
      }),
    };
    if (result.success !== undefined) detail.resultSuccess = result.success;
    if (score && score.scaled !== undefined) detail.resultScore = score.scaled;
    this.dispatchEvent(new CustomEvent("user-engagement", { bubbles: true, composed: true, detail }));
  }
  // SCORM 1.2 scores are out of 100 unless the course says otherwise
  _scoreOf(outcome) {
    const s = outcome.score;
    if (!s) return null;
    const out = {};
    if (s.raw !== null) {
      const known = s.max !== null || (this._about && this._about.version === "1.2");
      Object.assign(out, { raw: s.raw, min: s.min === null ? 0 : s.min }, known ? { max: s.max === null ? 100 : s.max } : {});
    }
    if (s.scaled !== null) out.scaled = s.scaled;
    else if (out.max !== undefined && out.max > out.min) out.scaled = (out.raw - out.min) / (out.max - out.min);
    return out;
  }
  xapiFingerprint() {
    return `scorm-player\u0001${this.course || ""}`;
  }

  // ---- buttons ----
  async _ask() {
    this._asking = true;
    this._playing = false;
    await this.updateComplete;
    const keep = this.shadowRoot.querySelector("#keep");
    if (keep) keep.focus();
  }
  _startOver() {
    this._forget();
    this.start();
  }
  async _toggleFull() {
    const block = this.shadowRoot.querySelector(".ddd-block");
    try {
      if (this._full) await globalThis.document.exitFullscreen();
      else await block.requestFullscreen();
    } catch {
      // the browser said no; nothing changes
    }
  }
  _fullChanged() {
    this._full = this.shadowRoot.fullscreenElement === this.shadowRoot.querySelector(".ddd-block") && this.shadowRoot.fullscreenElement !== null;
  }

  // ---- drawing ----
  get _title() {
    return this.heading || (this._about && this._about.title) || this.t.course;
  }
  get _status() {
    const o = this._state && this._state.outcome;
    if (!o) return this.t.notStarted;
    const said = !o.complete ? this.t.inProgress : o.success === true ? this.t.passed : o.success === false ? this.t.failed : this.t.completed;
    const score = o.complete ? this._scoreOf(o) : null;
    if (!score) return said;
    const shown = score.scaled !== undefined ? `${Math.round(score.scaled * 100)}%` : String(score.raw);
    return `${said} · ${this.t.score.replace("{score}", () => shown)}`;
  }
  _cover() {
    if (!this.course) return html`<p>${this._haxstate ? this.t.noCourse : this.t.unavailable}</p>`;
    if (this._problem) return html`<p>${this.t[this._problem]}</p>`;
    if (this._loading || !this._about) return html`<p>${this.t.loading}</p>`;
    if (this._haxstate) return html`<p>${this.t.editing}</p>`;
    if (this._asking) {
      return html`<p id="ask">${this.t.startOverAsk}</p>
        <div class="choice" role="group" aria-labelledby="ask">
          <button id="keep" class="go" @click="${() => this.start()}"><simple-icon-lite icon="av:play-arrow"></simple-icon-lite>${this.t.keep}</button>
          <button class="go plain" @click="${this._startOver}"><simple-icon-lite icon="av:replay"></simple-icon-lite>${this.t.erase}</button>
        </div>`;
    }
    return html`<button class="go" @click="${() => this.start()}"><simple-icon-lite icon="av:play-arrow"></simple-icon-lite>${this._state ? this.t.resume : this.t.start}</button>`;
  }
  render() {
    const done = !!(this._state && this._state.outcome && this._state.outcome.complete);
    const ready = !!this._about && !this._haxstate && !this._problem;
    const canFill = globalThis.document && globalThis.document.fullscreenEnabled;
    const actions = html`${ready && this._state && !this._asking
      ? html`<button class="ddd-block-action has-text" @click="${this._ask}"><simple-icon-lite icon="av:replay"></simple-icon-lite>${this.t.startOver}</button>`
      : nothing}
    ${ready && canFill && this._playing
      ? html`<button class="ddd-block-action has-text" @click="${this._toggleFull}"><simple-icon-lite icon="${this._full ? "icons:fullscreen-exit" : "icons:fullscreen"}"></simple-icon-lite>${this._full ? this.t.exitFullScreen : this.t.fullScreen}</button>`
      : nothing}`;
    return html`<div class="ddd-block" role="group" aria-labelledby="hdr">
      ${renderDDDBlockHeader({ id: "hdr", icon: "social:school", label: this.t.course, title: this._title, actions, done, doneLabel: this.t.completed })}
      <div class="ddd-block-body">
        <div class="stage">
          ${this._playing
            ? html`<iframe name="${this._boot}" src="${this._frameSrc}" title="${this._title}" sandbox="${SANDBOX}" allow="fullscreen; autoplay" referrerpolicy="same-origin"></iframe>`
            : html`<div class="cover">${this._cover()}</div>`}
        </div>
      </div>
      ${ready ? html`<div class="ddd-block-footer"><p class="status" role="status">${this._status}</p></div>` : nothing}
    </div>`;
  }

  /** Where the editor finds this block's settings labels in other languages. */
  static get haxPropertiesLocales() {
    return { localesPath: new URL("./locales", import.meta.url).href, locales: LOCALES };
  }

  static get haxProperties() {
    return new URL("./scorm-player.haxProperties.json", import.meta.url).href;
  }
  haxHooks() {
    return { editModeChanged: "haxeditModeChanged", activeElementChanged: "haxactiveElementChanged" };
  }
  haxeditModeChanged(value) {
    this._haxstate = value;
    if (value) this._playing = false;
  }
  haxactiveElementChanged(el, value) {
    if (value) this._haxstate = value;
  }
}

if (!globalThis.customElements.get(ScormPlayer.tag)) globalThis.customElements.define(ScormPlayer.tag, ScormPlayer);
