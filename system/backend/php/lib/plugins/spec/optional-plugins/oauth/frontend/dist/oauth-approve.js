// <oauth-approve>: the page an app sends a person to. They sign in if they are not, see which app asks for what, and
// approve or refuse. A plain custom element with no dependencies; every value from the request is shown as text.
import { words, fill } from "./words.js";

const ENGLISH = {
  signIn: "Sign in",
  userName: "User name",
  password: "Password",
  wrongPassword: "That user name and password did not work.",
  notReached: "This site could not be reached. Try again.",
  signInToContinue: "Sign in to continue",
  appWants: "An app wants to use this site as you. Sign in to see what it asks for.",
  cannotApprove: "This request cannot be approved",
  nothingApproved: "Nothing was approved. You can close this page.",
  approve: "Approve",
  doNotApprove: "Do not approve",
  approved: "Approved",
  notApproved: "Not approved",
  goingBack: "Taking you back to the app.",
  answerNotReached: "That did not reach this site. Try again.",
  letApp: "Let {app} use this site as you?",
  ifYouApprove: "If you approve, you go back to {address}. The app gave its own name; this site has not checked it. You can take this back at any time in Plugins, OAuth.",
};

const API = new URL("../../../", import.meta.url); // system/api/v1/
const PLUGIN = new URL("../", import.meta.url); // system/api/v1/plugins/oauth/

const STYLE = `
:host {
  display: block;
  color-scheme: light dark;
  --_surface: light-dark(#ffffff, #262626);
  --_text: light-dark(#262626, #ffffff);
  --_muted: light-dark(#314d64, #ccdae6);
  --_line: light-dark(#a2aaad, #58718a);
  --_accent: light-dark(#005fa9, #cce9ff);
  --_on-accent: light-dark(#ffffff, #001e44);
  --_error: light-dark(#5f2120, #fdeded);
  --_warn: light-dark(#fff4e5, #4a3300);
  font: 16px/1.5 system-ui, sans-serif;
  color: var(--_text);
}
[hidden] { display: none !important; }
* { box-sizing: border-box; }
.card { max-width: 480px; margin: 6vh auto; padding: 24px 16px; background: var(--_surface); border: 1px solid var(--_line); border-radius: 8px; }
h1 { margin: 0 0 12px; font-size: 24px; line-height: 1.3; overflow-wrap: anywhere; }
p { margin: 0 0 12px; overflow-wrap: anywhere; }
.muted { color: var(--_muted); font-size: 14px; }
ul { list-style: none; margin: 0 0 16px; padding: 0; }
li { padding: 12px 0; border-top: 1px solid var(--_line); }
.write { background: var(--_warn); padding: 12px; }
label { display: block; font-weight: 700; }
li label { display: flex; gap: 8px; align-items: start; }
li input { width: 20px; height: 20px; flex: none; margin: 2px 0 0; }
.field { margin: 0 0 12px; }
.field input { width: 100%; min-height: 44px; margin-top: 4px; padding: 8px; font: inherit; color: inherit; background: var(--_surface); border: 1px solid var(--_muted); border-radius: 4px; }
.row { display: flex; flex-wrap: wrap; gap: 12px; }
button { min-height: 44px; padding: 8px 20px; font: inherit; font-weight: 700; border-radius: 4px; border: 1px solid var(--_accent); background: var(--_accent); color: var(--_on-accent); cursor: pointer; }
button.plain { background: transparent; color: var(--_accent); }
button[disabled] { opacity: 0.6; cursor: progress; }
:focus-visible { outline: 2px solid var(--_accent); outline-offset: 2px; }
.err { color: var(--_error); font-weight: 700; }
`;

const make = (tag, props = {}, kids = []) => {
  const el = document.createElement(tag);
  Object.entries(props).forEach(([k, v]) => { if (k === "text") el.textContent = v; else el.setAttribute(k, v); });
  kids.forEach((k) => el.appendChild(k));
  return el;
};

class OauthApprove extends HTMLElement {
  constructor() {
    super();
    this.attachShadow({ mode: "open" });
  }

  async connectedCallback() {
    // the server writes this page in English whoever asks, so the browser is what says the language
    this.t = await words("oauth-approve", ENGLISH, globalThis.navigator.language);
    this.lang = this.t === ENGLISH ? "en" : globalThis.navigator.language;
    this._card = make("div", { class: "card", "aria-live": "polite" });
    this.shadowRoot.append(make("style", { text: STYLE }), this._card);
    this._start();
  }

  _show(title, kids) {
    this._card.textContent = "";
    this._card.append(make("h1", { tabindex: "-1", text: title }), ...kids);
    this._card.querySelector("h1").focus();
  }

  async _call(url, init = {}) {
    const res = await globalThis.fetch(url, { credentials: "same-origin", ...init, headers: { accept: "application/json", ...(init.body ? { "content-type": "application/json" } : {}), ...(init.headers || {}) } });
    let body = null;
    try { body = await res.json(); } catch (e) { body = null; }
    return { ok: res.ok, status: res.status, body: body || {} };
  }

  async _start() {
    // a session this browser already has
    const r = await this._call(new URL("session/refresh", API), { method: "POST", body: "{}" }).catch(() => null);
    if (r && r.ok && r.body.jwt) return this._signedIn(r.body);
    this._signIn();
  }

  _signIn(message = "") {
    const user = make("input", { id: "u", autocomplete: "username", required: "" });
    const pass = make("input", { id: "p", type: "password", autocomplete: "current-password", required: "" });
    const err = make("p", { class: "err", role: "alert", text: message });
    err.hidden = !message;
    const go = make("button", { type: "submit", text: this.t.signIn });
    const form = make("form", {}, [
      make("div", { class: "field" }, [make("label", { for: "u", text: this.t.userName }), user]),
      make("div", { class: "field" }, [make("label", { for: "p", text: this.t.password }), pass]),
      err,
      go,
    ]);
    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      go.disabled = true;
      const r = await this._call(new URL("session/login", API), { method: "POST", body: JSON.stringify({ username: user.value, password: pass.value }) }).catch(() => null);
      if (r && r.ok && r.body.jwt) return this._signedIn(r.body);
      this._signIn(r ? this.t.wrongPassword : this.t.notReached);
    });
    this._show(this.t.signInToContinue, [make("p", { text: this.t.appWants }), form]);
  }

  _headers() {
    return { authorization: `Bearer ${this._session.jwt}`, "X-HAXCMS-User-Token": this._session.userToken || "" };
  }

  async _signedIn(session) {
    this._session = session;
    const asked = Object.fromEntries(new URLSearchParams(globalThis.location.search));
    const url = new URL("authorize", PLUGIN);
    url.search = globalThis.location.search;
    const r = await this._call(url, { headers: this._headers() }).catch(() => null);
    if (!r || !r.ok) {
      // never sent back to an address the request itself failed to prove
      this._show(this.t.cannotApprove, [make("p", { text: (r && (r.body.error_description || r.body.error)) || this.t.notReached }), make("p", { class: "muted", text: this.t.nothingApproved })]);
      return;
    }
    const { client, resource, scopes } = r.body;
    const picks = scopes.map((s) => {
      const box = make("input", { type: "checkbox" });
      box.checked = !s.write;
      box.disabled = !s.write;
      return { s, box };
    });
    const err = make("p", { class: "err", role: "alert", hidden: "" });
    const yes = make("button", { type: "button", text: this.t.approve });
    const no = make("button", { type: "button", class: "plain", text: this.t.doNotApprove });
    const decide = async (approve) => {
      yes.disabled = true;
      no.disabled = true;
      const scope = picks.filter((x) => x.box.checked).map((x) => x.s.scope).join(" ");
      const d = await this._call(new URL("authorize", PLUGIN), { method: "POST", headers: this._headers(), body: JSON.stringify({ ...asked, scope, approve }) }).catch(() => null);
      if (d && d.ok && d.body.redirect) {
        this._show(approve ? this.t.approved : this.t.notApproved, [make("p", { text: this.t.goingBack })]);
        globalThis.location.assign(d.body.redirect);
        return;
      }
      yes.disabled = false;
      no.disabled = false;
      err.textContent = (d && (d.body.error_description || d.body.error)) || this.t.answerNotReached;
      err.hidden = false;
    };
    yes.addEventListener("click", () => decide(true));
    no.addEventListener("click", () => decide(false));
    this._show(fill(this.t.letApp, { app: client.client_name }), [
      make("p", { text: resource.title }),
      make("ul", {}, picks.map(({ s, box }) => make("li", s.write ? { class: "write" } : {}, [make("label", {}, [box, make("span", { text: s.title })]), make("p", { class: "muted", text: s.description })]))),
      make("p", { class: "muted", text: fill(this.t.ifYouApprove, { address: new URL(client.redirect_uri).host }) }),
      err,
      make("div", { class: "row" }, [yes, no]),
    ]);
  }
}

if (!globalThis.customElements.get("oauth-approve")) globalThis.customElements.define("oauth-approve", OauthApprove);
