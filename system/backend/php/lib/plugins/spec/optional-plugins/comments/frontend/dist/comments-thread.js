// <comments-thread>: the comments of one page and a form to add one. A plain custom element with no dependencies.
//   page-id, page-slug   the page
//   route                the plugin's route (x/api/v1/plugins/comments/); without it, a static copy: the comments come
//                        from the published page and there is no form
//   guests               visitors who are not signed in may comment
//   can-read             visitors who are not signed in may read
// Every comment is shown as text, never as markup.
const STYLE = `
:host {
  display: block;
  color-scheme: light dark;
  --_surface: light-dark(var(--ddd-theme-default-white, #ffffff), var(--ddd-theme-default-coalyGray, #262626));
  --_text: light-dark(var(--ddd-theme-default-coalyGray, #262626), var(--ddd-theme-default-white, #ffffff));
  --_muted: light-dark(var(--ddd-theme-default-slateGray, #314d64), var(--ddd-theme-default-slateLight, #ccdae6));
  --_line: light-dark(var(--ddd-theme-default-limestoneGray, #a2aaad), var(--ddd-theme-default-slateGray, #314d64));
  --_control: light-dark(var(--ddd-theme-default-slateGray, #314d64), var(--ddd-theme-default-limestoneGray, #a2aaad));
  --_accent: light-dark(var(--ddd-theme-default-link, #005fa9), var(--ddd-theme-default-linkLight, #cce9ff));
  --_on-accent: light-dark(var(--ddd-theme-default-white, #ffffff), var(--ddd-theme-default-nittanyNavy, #001e44));
  --_error: light-dark(var(--ddd-theme-default-error, #5f2120), var(--ddd-theme-default-errorLight, #fdeded));
  font-family: var(--ddd-font-primary, system-ui, sans-serif);
  font-size: var(--ddd-font-size-4xs, 16px);
  line-height: 1.5;
  color: var(--_text);
}
:host([hidden]), [hidden] { display: none !important; }
* { box-sizing: border-box; }
section { margin: var(--ddd-spacing-6, 24px) 0 0; padding: var(--ddd-spacing-4, 16px) 0 0; border-top: 1px solid var(--_line); background: var(--_surface); }
h2 { margin: 0 0 var(--ddd-spacing-3, 12px); font-size: var(--ddd-font-size-s, 22px); line-height: 1.3; }
ul { list-style: none; margin: 0 0 var(--ddd-spacing-5, 20px); padding: 0; }
li { padding: var(--ddd-spacing-3, 12px) 0; border-bottom: 1px solid var(--_line); }
.who { font-weight: 700; }
.when, .hint { color: var(--_muted); font-size: 14px; }
.when { margin-inline-start: var(--ddd-spacing-2, 8px); }
.body { margin: var(--ddd-spacing-1, 4px) 0 0; white-space: pre-wrap; overflow-wrap: anywhere; }
form { display: grid; gap: var(--ddd-spacing-3, 12px); max-width: 640px; }
label { display: block; font-weight: 700; margin: 0 0 var(--ddd-spacing-1, 4px); }
input, textarea { width: 100%; font: inherit; color: inherit; background: var(--_surface); border: 1px solid var(--_control); border-radius: var(--ddd-radius-xs, 4px); padding: var(--ddd-spacing-2, 8px); }
textarea { min-height: 104px; resize: vertical; }
button { justify-self: start; min-height: 44px; font: inherit; font-weight: 700; padding: var(--ddd-spacing-2, 8px) var(--ddd-spacing-5, 20px); border: 0; border-radius: var(--ddd-radius-xs, 4px); background: var(--_accent); color: var(--_on-accent); cursor: pointer; }
button[aria-disabled="true"] { opacity: 0.7; cursor: progress; }
input:focus-visible, textarea:focus-visible, button:focus-visible { outline: 2px solid var(--_accent); outline-offset: 2px; }
.trap { position: absolute; inset-inline-start: -9999px; }
.err { color: var(--_error); font-weight: 700; }
p { margin: 0; }
`;

const make = (tag, props = {}, kids = []) => {
  const el = document.createElement(tag);
  Object.entries(props).forEach(([k, v]) => { if (k === "text") el.textContent = v; else el.setAttribute(k, v); });
  kids.forEach((k) => el.appendChild(k));
  return el;
};

class CommentsThread extends HTMLElement {
  constructor() {
    super();
    this.attachShadow({ mode: "open" });
  }

  connectedCallback() {
    if (this._built) return;
    this._built = true;
    this._heading = make("h2", { id: "h", text: "Comments" });
    this._list = make("ul", { "aria-labelledby": "h", hidden: "" });
    this._empty = make("p", { class: "hint", hidden: "", text: "No comments yet." });
    this.shadowRoot.append(make("style", { text: STYLE }), make("section", { "aria-labelledby": "h" }, [this._heading, this._list, this._empty]));
    if (this.getAttribute("route")) this._form();
    this._load();
  }

  /** The editor's session, when this browser is signed in to the site. */
  _auth() {
    const cms = globalThis.HAXCMS && globalThis.HAXCMS.instance;
    const jwt = cms && cms.store && cms.store.jwt;
    return jwt ? { authorization: `Bearer ${jwt}` } : {};
  }

  _url() {
    return new URL(`${this.getAttribute("route")}pages/${encodeURIComponent(this.getAttribute("page-id"))}/comments`, document.baseURI).href;
  }

  async _load() {
    let items = [];
    try {
      items = this.getAttribute("route") ? await this._live() : await this._published();
    } catch (e) {
      items = null;
    }
    if (items === null) return;
    this._show(items);
  }

  async _live() {
    const auth = this._auth();
    if (!this.hasAttribute("can-read") && !auth.authorization) return null;
    const res = await globalThis.fetch(this._url(), { headers: { accept: "application/json", ...auth }, credentials: "same-origin" });
    return res.ok ? res.json() : null;
  }

  /** A static copy: the published page carries its approved comments. */
  async _published() {
    const res = await globalThis.fetch(new URL(this.getAttribute("page-slug") || "./", document.baseURI).href);
    if (!res.ok) return null;
    const doc = new DOMParser().parseFromString(await res.text(), "text/html");
    const items = Array.from(doc.querySelectorAll(".hax-comments li")).map((li) => {
      const who = li.querySelector("strong");
      const name = who ? who.textContent : "";
      if (who) who.remove();
      return { authorName: name, body: li.textContent.trim(), status: "approved" };
    });
    // nothing to read and nowhere to write: no empty box on the page
    this.hidden = !items.length;
    return items;
  }

  _show(items) {
    this._list.textContent = "";
    items.forEach((c) => {
      const head = make("p", {}, [make("span", { class: "who", text: c.authorName || "Someone" })]);
      const at = c.at ? new Date(c.at) : null;
      if (at && !Number.isNaN(at.getTime())) head.appendChild(make("time", { class: "when", datetime: c.at, text: at.toLocaleDateString(undefined, { dateStyle: "medium" }) }));
      if (c.status === "pending") head.appendChild(make("span", { class: "when", text: "Waiting for review" }));
      this._list.appendChild(make("li", {}, [head, make("p", { class: "body", text: c.body })]));
    });
    this._list.hidden = !items.length;
    this._empty.hidden = !!items.length;
  }

  _form() {
    const signedIn = !!this._auth().authorization;
    if (!signedIn && !this.hasAttribute("guests")) return;
    this._name = make("input", { id: "n", name: "name", maxlength: "60", autocomplete: "name", required: "" });
    this._text = make("textarea", { id: "c", name: "comment", maxlength: "2000", required: "", "aria-describedby": "s" });
    // people never see this field; software that fills in every field does
    this._trap = make("input", { id: "w", name: "website", tabindex: "-1", autocomplete: "off" });
    this._status = make("p", { id: "s", class: "hint", role: "status", text: signedIn ? "" : "Your name and comment appear here after an editor approves them." });
    this._send = make("button", { type: "submit", text: "Post comment" });
    const form = make("form", { "aria-label": "Add a comment", novalidate: "" }, [
      ...(signedIn ? [] : [make("div", {}, [make("label", { for: "n", text: "Your name" }), this._name])]),
      make("div", {}, [make("label", { for: "c", text: "Add a comment" }), this._text]),
      make("div", { class: "trap", "aria-hidden": "true" }, [make("label", { for: "w", text: "Leave this empty" }), this._trap]),
      this._status,
      this._send,
    ]);
    form.addEventListener("submit", (e) => { e.preventDefault(); this._post(signedIn); });
    this.shadowRoot.querySelector("section").appendChild(form);
  }

  _say(text, error) {
    this._status.textContent = text;
    this._status.className = error ? "err" : "hint";
  }

  _refuse(field, text) {
    this._say(text, true);
    field.setAttribute("aria-invalid", "true");
    field.focus();
  }

  async _post(signedIn) {
    if (this._sending) return;
    [this._name, this._text].forEach((f) => f.removeAttribute("aria-invalid"));
    if (!signedIn && !this._name.value.trim()) return this._refuse(this._name, "Add your name first.");
    if (!this._text.value.trim()) return this._refuse(this._text, "Write a comment first.");
    this._sending = true;
    this._send.setAttribute("aria-disabled", "true");
    let res = null;
    let answer = null;
    try {
      res = await globalThis.fetch(this._url(), {
        method: "POST",
        credentials: "same-origin",
        headers: { "content-type": "application/json", accept: "application/json", ...this._auth() },
        body: JSON.stringify({ body: this._text.value, name: this._name.value, website: this._trap.value }),
      });
      answer = await res.json();
    } catch (e) {
      answer = null;
    }
    this._sending = false;
    this._send.removeAttribute("aria-disabled");
    if (!res) return this._say("That did not reach the site. Check your connection and try again.", true);
    if (!res.ok) return this._say((answer && typeof answer.error === "string" && answer.error) || "The site could not take your comment just now. Please try again in a moment.", true);
    this._text.value = "";
    this._say(answer && answer.status === "pending" ? "Thanks. Your comment is waiting for review." : "Your comment is posted.");
    this._load();
  }
}

if (!globalThis.customElements.get("comments-thread")) globalThis.customElements.define("comments-thread", CommentsThread);
