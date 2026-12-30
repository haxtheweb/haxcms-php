/**
 * Copyright 2026 cjh6976-prog, Brandon Park, The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 */
import { LOCALES } from "./words.js";

// The site's own copies of these modules (spec/07, Authoring): one Lit, the admin's own styles and HAX's code editor.
const MODULES = globalThis.WCGlobalBasePath || (globalThis.__appCDN ? `${globalThis.__appCDN}build/es6/node_modules/` : "/node_modules/");
const lib = (path) => import(new URL(MODULES + path, globalThis.document.baseURI).href);
const [{ LitElement, html, css, nothing }, { HaxUiAdminStyles, HaxUiAdminIcons }, { I18NMixin }] = await Promise.all([
  lib("lit/index.js"),
  lib("@haxtheweb/d-d-d/lib/HaxUiAdminStyles.js"),
  lib("@haxtheweb/i18n-manager/lib/I18NMixin.js"),
]);
// what the screen is built from: each upgrades in place when it arrives
for (const path of ["simple-icon/lib/simple-icon-lite.js", "hax-iconset/lib/simple-hax-iconset.js", "simple-fields/lib/simple-fields-field.js", "code-editor/code-editor.js"]) {
  lib(`@haxtheweb/${path}`).catch((e) => console.warn(`custom-code-editor: ${path} did not load`, e));
}

const PARTS = ["css", "js"];
// how long the sandbox gets to answer before a check gives up
const CHECK_MS = 4000;
// how long after the last key the preview follows the CSS
const FOLLOW_MS = 400;
// how long an editor gets to show what it was given before its changes are taken as typing anyway
const ECHO_MS = 3000;

/**
 * What is wrong with a piece of CSS that a browser would quietly swallow: a comment, quote or block that never ends,
 * or a } with nothing to close. CSS has no syntax errors a browser reports, and each of these makes it drop every
 * rule after it. Returns the key of the message in the element's words, or "" when none is found.
 * @param {string} code
 * @returns {string}
 */
export function cssProblem(code) {
  const text = String(code);
  let depth = 0;
  for (let i = 0; i < text.length; i++) {
    const c = text[i];
    if (c === "/" && text[i + 1] === "*") {
      const end = text.indexOf("*/", i + 2);
      if (end === -1) return "cssOpen";
      i = end + 1;
    } else if (c === '"' || c === "'") {
      let j = i + 1;
      while (j < text.length && text[j] !== c && text[j] !== "\n") j += text[j] === "\\" ? 2 : 1;
      if (text[j] !== c) return "cssOpen";
      i = j;
    } else if (c === "{") depth++;
    else if (c === "}" && --depth < 0) return "cssClose";
  }
  return depth > 0 ? "cssOpen" : "";
}

/**
 * Runs inside the sandbox, never in the admin page. Puts the draft CSS on the sample page, and for JavaScript either
 * only reads it (`check`) or reads and then runs it (`run`), telling the editor what happened. Reading is
 * `new Function`, which builds and never calls: a draft with a syntax error is reported without any of it running.
 * @param {object} d  { css, js, mode, run }
 */
function sandbox(d) {
  const say = (kind, message) => globalThis.parent.postMessage({ type: "custom-code-preview", run: d.run, kind, message: String(message || "").slice(0, 500) }, "*");
  globalThis.document.getElementById("draft").textContent = d.css;
  if (d.mode === "css") return say("shown");
  try {
    new Function(d.js);
  } catch (e) {
    // a page that allows no eval cannot read it ahead of time: said, so the editor does not call it good
    return say(e instanceof SyntaxError ? "syntax" : "unread", e.message);
  }
  if (d.mode === "check") return say("read");
  globalThis.addEventListener("error", (e) => say("error", e.message));
  globalThis.addEventListener("unhandledrejection", (e) => say("error", e.reason));
  const script = globalThis.document.createElement("script");
  script.nonce = d.nonce;
  script.textContent = `${d.js}\n//# sourceURL=custom-code-preview.js`;
  globalThis.document.body.append(script);
  say("ran");
}

// what the preview shows the code on: ordinary page content, the same for every site
const SAMPLE =
  '<main><h1>Sample heading</h1><p>Sample paragraph with <a href="#">a link</a>, <strong>bold</strong> and <em>italic</em> text.</p>' +
  "<h2>Second heading</h2><ul><li>First item</li><li>Second item</li></ul><blockquote>A quotation.</blockquote>" +
  '<p><button type="button">A button</button></p><table><thead><tr><th>Name</th><th>Value</th></tr></thead><tbody><tr><td>One</td><td>1</td></tr></tbody></table></main>';

/**
 * The document the sandbox loads. The drafts travel as data (JSON with every < escaped), never as markup, and the
 * page can reach nothing: no network, no forms, no other origin.
 * @param {object} draft  { css, js, mode, run }
 * @returns {string}
 */
export function previewDocument(draft) {
  // an inline frame is held to the admin page's own policy too, so its scripts carry that page's nonce
  const tagged = globalThis.document.querySelector("script[nonce]");
  const nonce = ((tagged && tagged.nonce) || globalThis.crypto.randomUUID()).replace(/[^A-Za-z0-9+/=_-]/g, "");
  const data = JSON.stringify({ css: String(draft.css || ""), js: String(draft.js || ""), mode: draft.mode, run: draft.run, nonce }).replace(/</g, "\\u003c");
  return (
    `<!doctype html><html lang="en"><head><meta charset="utf-8">` +
    `<meta http-equiv="Content-Security-Policy" content="default-src 'none'; script-src 'nonce-${nonce}' 'unsafe-eval'; style-src 'unsafe-inline'; img-src data:; font-src data:; connect-src 'none'; form-action 'none'; base-uri 'none'">` +
    `<style>body{font-family:sans-serif;margin:16px;line-height:1.5}table{border-collapse:collapse}td,th{border:1px solid;padding:4px 8px}</style><style id="draft"></style></head>` +
    `<body>${SAMPLE}<script nonce="${nonce}">(${sandbox.toString()})(${data});</script></body></html>`
  );
}

/**
 * `custom-code-editor`
 * The custom-code plugin's screen (spec/07 7.1a): the site's CSS and JavaScript, a switch for each, and a preview on
 * sample content that runs in a sandbox. It reaches the server only through `pluginHost`; saving asks for a fresh
 * sign-in check, which the host page handles. Nothing typed here is run in the admin page.
 * @element custom-code-editor
 */
export class CustomCodeEditor extends I18NMixin(LitElement) {
  static get tag() {
    return "custom-code-editor";
  }

  static get properties() {
    return {
      /** set by the page that hosts this screen, before it is added */
      pluginHost: { type: Object, attribute: false },
      _code: { state: true },
      _problems: { state: true },
      _notice: { state: true },
      _off: { state: true },
      _busy: { state: true },
      _loading: { state: true },
      _error: { state: true },
      _preview: { state: true },
    };
  }

  constructor() {
    super();
    this.pluginHost = null;
    this._code = { css: { enabled: false, code: "" }, js: { enabled: false, code: "" } };
    this._problems = { css: "", js: "" };
    this._notice = "";
    this._off = "";
    this._busy = false;
    this._loading = true;
    this._error = "";
    this._preview = "";
    this._saved = "";
    this._run = 0;
    this._timer = null;
    // an editor reports "" while it starts, then what it was given: only what comes after that is typing
    this._echoed = { css: false, js: false };
    this._echoTimer = null;
    this._onMessage = (e) => this._heard(e);
    this.t = this.t || {};
    this.t = {
      ...this.t,
      intro: "This code runs on every page of this site, for every visitor. Saving asks you to confirm it's you.",
      css: "CSS",
      js: "JavaScript",
      load: "On every page",
      preview: "Preview",
      previewNote: "The preview is a sandbox with sample content. It can't reach this site or the network.",
      runJs: "Run JavaScript in preview",
      save: "Save",
      saved: "Saved",
      loading: "Loading…",
      loadFailed: "This screen could not be loaded.",
      saveFailed: "These settings could not be saved.",
      notConfirmed: "Not saved: you didn't confirm it's you.",
      offLink: "Open the site without this code",
      offNote: "If this code breaks the site, add ?custom-code=off to any page address to open it without the code.",
      cssOpen: "A comment, quote or { is never closed, so what follows is ignored.",
      cssClose: "There is a } with no { before it.",
      jsSyntax: "JavaScript has a mistake and won't run:",
      jsError: "JavaScript stopped with an error:",
      jsRan: "JavaScript ran in the preview.",
      jsUnread: "JavaScript could not be checked before saving.",
      fixFirst: "Fix what is marked before saving, or turn that part off.",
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
          font-family: var(--hax-ui-admin-font-family);
          font-size: var(--hax-ui-admin-font-size);
          color: var(--hax-ui-text);
        }
        p {
          margin: 0;
          line-height: 1.4;
        }
        .muted {
          color: var(--hax-ui-text-muted);
        }
        .columns {
          display: grid;
          grid-template-columns: minmax(0, 3fr) minmax(0, 2fr);
          gap: var(--hax-ui-gap-lg);
          margin-top: var(--hax-ui-gap-lg);
        }
        @media (max-width: 900px) {
          .columns {
            grid-template-columns: minmax(0, 1fr);
          }
        }
        section {
          display: flex;
          flex-direction: column;
          gap: var(--hax-ui-gap);
          min-width: 0;
          margin-bottom: var(--hax-ui-gap-lg);
        }
        h3 {
          margin: 0;
          font-size: var(--hax-ui-admin-font-size);
          font-weight: var(--ddd-font-weight-bold, 700);
        }
        code-editor {
          display: block;
          min-height: 220px;
          border: 1px solid var(--hax-ui-line-strong);
          border-radius: var(--hax-ui-radius);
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
        .check {
          display: flex;
          flex-direction: row-reverse;
          align-items: center;
          justify-content: flex-end;
          gap: var(--hax-ui-gap-md);
          min-height: var(--hax-ui-row-height);
        }
        .check .label {
          cursor: pointer;
          font-weight: var(--ddd-font-weight-medium, 500);
        }
        .check simple-fields-field {
          flex: none;
          min-height: 0;
          padding: 0;
          border: 0;
        }
        .problem {
          display: flex;
          align-items: flex-start;
          gap: var(--hax-ui-gap);
          color: var(--hax-ui-danger);
          font-weight: var(--ddd-font-weight-bold, 700);
          overflow-wrap: anywhere;
        }
        .problem simple-icon-lite {
          flex: none;
          --simple-icon-width: var(--ddd-icon-4xs, 20px);
          --simple-icon-height: var(--ddd-icon-4xs, 20px);
        }
        iframe {
          width: 100%;
          height: 360px;
          box-sizing: border-box;
          border: 1px solid var(--hax-ui-line-strong);
          border-radius: var(--hax-ui-radius);
          background-color: var(--ddd-theme-default-white, #ffffff);
        }
        .acts {
          display: flex;
          flex-wrap: wrap;
          align-items: center;
          gap: var(--hax-ui-gap-md);
        }
        .gap {
          margin-top: var(--hax-ui-gap);
        }
        a {
          color: var(--hax-ui-link, inherit);
        }
      `,
    ];
  }

  connectedCallback() {
    super.connectedCallback();
    globalThis.addEventListener("message", this._onMessage);
    this._load();
  }

  disconnectedCallback() {
    super.disconnectedCallback();
    globalThis.removeEventListener("message", this._onMessage);
    globalThis.clearTimeout(this._timer);
    globalThis.clearTimeout(this._echoTimer);
    if (this._settle) this._settle({ kind: "gone", message: "" });
  }

  /** What would be saved, as one string, to tell whether anything changed. */
  _shape() {
    return JSON.stringify(PARTS.map((part) => [this._code[part].enabled, this._code[part].code]));
  }

  async _load() {
    if (!this.pluginHost) return;
    this._loading = true;
    this._error = "";
    try {
      const said = await this.pluginHost.call("customCodeGet");
      const part = (p) => ({ enabled: !!(said[p] && said[p].enabled === true), code: said[p] && typeof said[p].code === "string" ? said[p].code : "" });
      this._code = { css: part("css"), js: part("js") };
      this._off = typeof said.off === "string" ? said.off : "";
      this._saved = this._shape();
      this._problems = { css: this.t[cssProblem(this._code.css.code)] || "", js: "" };
      this._echoed = { css: false, js: false };
      globalThis.clearTimeout(this._echoTimer);
      this._echoTimer = globalThis.setTimeout(() => {
        this._echoed = { css: true, js: true };
      }, ECHO_MS);
      this._show("css");
    } catch {
      this._error = this.t.loadFailed;
    }
    this._loading = false;
  }

  /** One part changed: the page knows there is something unsaved, and the preview follows the CSS. */
  _set(part, change) {
    const next = { ...this._code[part], ...change };
    if (next.enabled === this._code[part].enabled && next.code === this._code[part].code) return;
    this._code = { ...this._code, [part]: next };
    this._notice = "";
    if (part === "css") {
      this._problems = { ...this._problems, css: this.t[cssProblem(next.code)] || "" };
      globalThis.clearTimeout(this._timer);
      this._timer = globalThis.setTimeout(() => this._show("css"), FOLLOW_MS);
    } else if ("code" in change) {
      this._problems = { ...this._problems, js: "" };
    }
    if (this.pluginHost) this.pluginHost.setUnsaved(this._shape() !== this._saved);
  }

  /** What an editor reports. Until it has shown what it was given, a report is it starting up, not someone typing. */
  _typed(part, value) {
    const code = typeof value === "string" ? value : "";
    if (!this._echoed[part]) {
      if (code !== this._code[part].code) return;
      this._echoed = { ...this._echoed, [part]: true };
    }
    this._set(part, { code });
  }

  /** Loads the sandbox with the drafts: `css` shows the styles only, `run` also runs the JavaScript. */
  _show(mode) {
    globalThis.clearTimeout(this._timer);
    this._run += 1;
    this._preview = previewDocument({ css: this._code.css.code, js: this._code.js.code, mode, run: this._run });
  }

  /** What a sandbox said. Only this screen's own frames are heard, and only about the latest draft. */
  _heard(e) {
    const said = e.data;
    if (!said || said.type !== "custom-code-preview" || typeof said.kind !== "string") return;
    const shown = this.shadowRoot ? this.shadowRoot.querySelector("iframe") : null;
    const message = typeof said.message === "string" ? said.message : "";
    if (this._checking && e.source === this._checking.contentWindow && said.run === this._checkRun) {
      if (this._settle) this._settle({ kind: said.kind, message });
      return;
    }
    if (!shown || e.source !== shown.contentWindow || said.run !== this._run) return;
    if (said.kind === "syntax") this._problems = { ...this._problems, js: `${this.t.jsSyntax} ${message}` };
    else if (said.kind === "error") this._notice = `${this.t.jsError} ${message}`;
    else if (said.kind === "ran") this._notice = this.t.jsRan;
    else if (said.kind === "unread") this._notice = this.t.jsUnread;
  }

  /**
   * Reads the JavaScript in a sandbox of its own, without running it.
   * @returns {Promise<{kind: string, message: string}>}  kind: read, syntax, unread, or late when nothing answered
   */
  _checkJs() {
    return new Promise((resolve) => {
      const frame = globalThis.document.createElement("iframe");
      frame.setAttribute("sandbox", "allow-scripts");
      frame.setAttribute("aria-hidden", "true");
      frame.hidden = true;
      this._checking = frame;
      this._checkRun = `check-${Date.now()}`;
      const done = (answer) => {
        globalThis.clearTimeout(timer);
        this._settle = null;
        this._checking = null;
        frame.remove();
        resolve(answer);
      };
      const timer = globalThis.setTimeout(() => done({ kind: "late", message: "" }), CHECK_MS);
      this._settle = done;
      frame.srcdoc = previewDocument({ css: "", js: this._code.js.code, mode: "check", run: this._checkRun });
      this.shadowRoot.append(frame);
    });
  }

  async _save() {
    if (this._busy || !this.pluginHost) return;
    this._busy = true;
    this._notice = "";
    this._error = "";
    const problems = { css: this.t[cssProblem(this._code.css.code)] || "", js: "" };
    let unread = false;
    if (this._code.js.enabled && /[^ \t\n]/.test(this._code.js.code)) {
      const read = await this._checkJs();
      if (read.kind === "syntax") problems.js = `${this.t.jsSyntax} ${read.message}`;
      unread = read.kind !== "read" && read.kind !== "syntax";
    }
    this._problems = problems;
    // a part that is off is saved as it is: only code pages will load has to be right
    if ((problems.css && this._code.css.enabled) || problems.js) {
      this._error = this.t.fixFirst;
      this._busy = false;
      return;
    }
    try {
      const said = await this.pluginHost.call("customCodeSave", { body: { css: this._code.css, js: this._code.js } });
      const part = (p) => ({ enabled: said[p].enabled === true, code: String(said[p].code) });
      this._code = { css: part("css"), js: part("js") };
      this._saved = this._shape();
      this.pluginHost.setUnsaved(false);
      this._notice = unread ? `${this.t.saved}. ${this.t.jsUnread}` : this.t.saved;
      this.pluginHost.notify(this.t.saved, "success");
    } catch (e) {
      const code = e && e.body && typeof e.body === "object" ? e.body.code : "";
      this._error = code === "REAUTH_REQUIRED" ? this.t.notConfirmed : (e && e.message) || this.t.saveFailed;
    }
    this._busy = false;
  }

  _part(part, label) {
    const value = this._code[part];
    return html`<section>
      <h3 id="${part}-title">${label}</h3>
      <div class="check">
        <span class="label" aria-hidden="true" @click="${() => this._set(part, { enabled: !value.enabled })}">${this.t.load}</span>
        <simple-fields-field
          class="hax-ui-simple-field"
          type="checkbox"
          label="${label}: ${this.t.load}"
          data-testid="custom-code-editor-load-${part}"
          .value="${value.enabled}"
          @value-changed="${(e) => this._set(part, { enabled: e.detail.value === true })}"
        ></simple-fields-field>
      </div>
      <code-editor
        language="${part === "js" ? "javascript" : "css"}"
        title="${label}"
        data-testid="custom-code-editor-code-${part}"
        .editorValue="${value.code}"
        @value-changed="${(e) => this._typed(part, e.detail.value)}"
      ></code-editor>
      ${
        this._problems[part]
          ? html`<p class="problem" role="alert"><simple-icon-lite icon="${HaxUiAdminIcons.error}" aria-hidden="true"></simple-icon-lite><span>${this._problems[part]}</span></p>`
          : nothing
      }
    </section>`;
  }

  render() {
    if (this._loading) return html`<p class="muted" role="status">${this.t.loading}</p>`;
    return html`
      <p>${this.t.intro}</p>
      <div class="columns">
        <div>
          ${this._part("css", this.t.css)} ${this._part("js", this.t.js)}
          <div class="acts">
            <button type="button" class="hax-ui-btn primary" data-testid="custom-code-editor-save" ?disabled="${this._busy}" @click="${this._save}">
              <simple-icon-lite icon="${HaxUiAdminIcons.check}" aria-hidden="true"></simple-icon-lite>
              ${this.t.save}
            </button>
            ${
              this._off
                ? html`<a href="${this._off}" target="_blank" rel="noopener noreferrer" data-testid="custom-code-editor-off">${this.t.offLink}</a>`
                : nothing
            }
          </div>
          <p class="muted gap">${this.t.offNote}</p>
          ${
            this._error
              ? html`<p class="problem gap" role="alert">
                  <simple-icon-lite icon="${HaxUiAdminIcons.error}" aria-hidden="true"></simple-icon-lite><span>${this._error}</span>
                </p>`
              : nothing
          }
        </div>
        <section aria-labelledby="preview-title">
          <h3 id="preview-title">${this.t.preview}</h3>
          <iframe sandbox="allow-scripts" title="${this.t.preview}" .srcdoc="${this._preview}"></iframe>
          <div class="acts">
            <button type="button" class="hax-ui-btn" data-testid="custom-code-editor-run" @click="${() => this._show("run")}">
              <simple-icon-lite icon="${HaxUiAdminIcons.preview}" aria-hidden="true"></simple-icon-lite>
              ${this.t.runJs}
            </button>
          </div>
          <p class="muted">${this.t.previewNote}</p>
          <p role="status" aria-live="polite">${this._notice}</p>
        </section>
      </div>
    `;
  }
}

globalThis.customElements.define(CustomCodeEditor.tag, CustomCodeEditor);
