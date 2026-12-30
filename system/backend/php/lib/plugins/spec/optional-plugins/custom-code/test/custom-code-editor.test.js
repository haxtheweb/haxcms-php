import { fixture, expect, html, waitUntil } from "@open-wc/testing";
import { cssProblem, previewDocument } from "../frontend/dist/custom-code-editor.js";

let saved, calls, host, refuse;
beforeEach(() => {
  saved = { css: { enabled: true, code: "a{color:red}" }, js: { enabled: false, code: "" } };
  calls = [];
  refuse = null;
  host = {
    unsaved: false,
    said: [],
    setUnsaved(on) { this.unsaved = on; },
    notify(text) { this.said.push(text); },
    async call(op, { body } = {}) {
      calls.push({ op, body });
      if (op === "customCodeGet") return structuredClone({ ...saved, updated: 5, maxBytes: 262144, off: "https://example.com/site/?custom-code=off" });
      if (refuse) throw refuse;
      saved = structuredClone(body);
      return { ...structuredClone(body), updated: 6 };
    },
  };
});

const open = async () => {
  const el = await fixture(html`<custom-code-editor .pluginHost="${host}"></custom-code-editor>`);
  await waitUntil(() => el.shadowRoot.querySelector('[data-testid="custom-code-editor-save"]'));
  return el;
};
const saves = () => calls.filter((c) => c.op === "customCodeSave");
const settled = (el) => waitUntil(() => !el._busy);

describe("cssProblem", () => {
  it("passes CSS a browser reads whole", () => {
    for (const code of ["", "a{color:red}", "/* } */ a{b:c}", 'a::before{content:"}"}', "@media (min-width:1px){a{b:c}}", "a{b:'\\''}"]) {
      expect(cssProblem(code), code).to.equal("");
    }
  });
  it("names what would swallow the rest of the file", () => {
    expect(cssProblem("a{color:red")).to.equal("cssOpen");
    expect(cssProblem("a{color:red}}")).to.equal("cssClose");
    expect(cssProblem("/* a{b:c}")).to.equal("cssOpen");
    expect(cssProblem('a{content:"x}')).to.equal("cssOpen");
  });
});

describe("previewDocument", () => {
  it("carries drafts as data: nothing typed becomes markup", () => {
    const doc = previewDocument({ css: "</style><img src=x onerror=alert(1)>", js: "</script><script>alert(2)</script>", mode: "run", run: 3 });
    expect(doc).to.not.contain("<img");
    expect(doc).to.not.contain("</script><script>alert(2)");
    expect(doc).to.contain("\\u003c/script>\\u003cscript>alert(2)");
    // one script tag, the sandbox's own
    expect(doc.match(/<script/g).length).to.equal(1);
  });
  it("locks the frame down: no network, no forms, no other base", () => {
    const doc = previewDocument({ css: "", js: "", mode: "css", run: 1 });
    for (const rule of ["default-src 'none'", "connect-src 'none'", "form-action 'none'", "base-uri 'none'"]) expect(doc).to.contain(rule);
  });
});

describe("custom-code-editor", () => {
  it("opens with what is saved, in a sandboxed preview, and passes the accessibility audit", async () => {
    const el = await open();
    const root = el.shadowRoot;
    expect(calls.map((c) => c.op)).to.deep.equal(["customCodeGet"]);
    expect(root.querySelector('[data-testid="custom-code-editor-code-css"]').editorValue).to.equal("a{color:red}");
    expect(root.querySelector('[data-testid="custom-code-editor-load-css"]').value).to.equal(true);
    expect(root.querySelector('[data-testid="custom-code-editor-load-js"]').value).to.equal(false);
    const frame = root.querySelector("iframe");
    expect(frame.getAttribute("sandbox")).to.equal("allow-scripts");
    expect(frame.getAttribute("title")).to.equal("Preview");
    expect(root.querySelector('[data-testid="custom-code-editor-off"]').getAttribute("href")).to.equal("https://example.com/site/?custom-code=off");
    // actions carry an icon and a label
    for (const id of ["save", "run"]) {
      const button = root.querySelector(`[data-testid="custom-code-editor-${id}"]`);
      expect(button.querySelector("simple-icon-lite")).to.not.equal(null);
      expect(button.textContent.trim()).to.not.equal("");
    }
    await expect(el).shadowDom.to.be.accessible({ ignoredRules: ["frame-tested"] });
  });

  it("a change marks the page unsaved, and a save sends both parts", async () => {
    const el = await open();
    el._set("css", { code: "b{color:blue}" });
    expect(host.unsaved).to.equal(true);
    el.shadowRoot.querySelector('[data-testid="custom-code-editor-save"]').click();
    await waitUntil(() => saves().length === 1);
    await settled(el);
    expect(saves()[0].body).to.deep.equal({ css: { enabled: true, code: "b{color:blue}" }, js: { enabled: false, code: "" } });
    expect(host.unsaved).to.equal(false);
    expect(host.said.length).to.equal(1);
  });

  it("CSS that would swallow the rest of the file is marked and not saved while it is on", async () => {
    const el = await open();
    el._set("css", { code: "a{color:red" });
    await el.updateComplete;
    expect(el.shadowRoot.querySelector(".problem").textContent).to.contain("never closed");
    el.shadowRoot.querySelector('[data-testid="custom-code-editor-save"]').click();
    await settled(el);
    expect(saves().length).to.equal(0);
    // switched off, it is kept as a draft
    el._set("css", { enabled: false });
    el.shadowRoot.querySelector('[data-testid="custom-code-editor-save"]').click();
    await waitUntil(() => saves().length === 1);
    await settled(el);
  });

  it("JavaScript with a syntax error is read in the sandbox, marked and not saved", async () => {
    const el = await open();
    el._set("js", { enabled: true, code: "let = ;" });
    el.shadowRoot.querySelector('[data-testid="custom-code-editor-save"]').click();
    await settled(el);
    expect(saves().length).to.equal(0);
    await el.updateComplete;
    expect(el.shadowRoot.querySelector(".problem").textContent).to.contain("JavaScript has a mistake");
    // fixed, it saves; reading it never ran it
    globalThis.__customCodeRan = false;
    el._set("js", { code: "globalThis.__customCodeRan = true;" });
    el.shadowRoot.querySelector('[data-testid="custom-code-editor-save"]').click();
    await waitUntil(() => saves().length === 1);
    await settled(el);
    expect(globalThis.__customCodeRan).to.equal(false);
  });

  it("a check that was not completed says so and keeps the draft", async () => {
    const el = await open();
    refuse = Object.assign(new Error("A fresh sign-in check is required"), { status: 403, body: { code: "REAUTH_REQUIRED", scope: "custom-code.save" } });
    el._set("css", { code: "c{}" });
    el.shadowRoot.querySelector('[data-testid="custom-code-editor-save"]').click();
    await settled(el);
    await el.updateComplete;
    expect(el.shadowRoot.querySelector(".problem").textContent).to.contain("confirm it's you");
    expect(host.unsaved).to.equal(true);
    expect(el._code.css.code).to.equal("c{}");
  });

  it("an editor starting up is not someone typing", async () => {
    const el = await open();
    const editor = el.shadowRoot.querySelector('[data-testid="custom-code-editor-code-css"]');
    const report = (value) => editor.dispatchEvent(new CustomEvent("value-changed", { detail: { value } }));
    // code-editor reports "" while it loads, then what it was given
    el._echoed = { css: false, js: false };
    report("");
    expect(el._code.css.code).to.equal("a{color:red}");
    expect(host.unsaved).to.equal(false);
    report("a{color:red}");
    report("a{color:blue}");
    expect(el._code.css.code).to.equal("a{color:blue}");
    expect(host.unsaved).to.equal(true);
  });

  it("the preview hears only its own frame", async () => {
    const el = await open();
    globalThis.postMessage({ type: "custom-code-preview", run: el._run, kind: "syntax", message: "forged" }, "*");
    globalThis.postMessage({ type: "custom-code-preview", run: el._run, kind: "ran", message: "" }, "*");
    await new Promise((done) => globalThis.addEventListener("message", done, { once: true }));
    await el.updateComplete;
    expect(el._problems.js).to.equal("");
    expect(el._notice).to.equal("");
  });
});
