// Element tests in the webcomponents monorepo style (web-test-runner + @open-wc/testing). Run with:
//   npx web-test-runner "test/**/*.test.js" --node-resolve
import { fixture, expect, html, waitUntil } from "@open-wc/testing";
import { explain } from "../frontend/dist/glossary-mount.js";

const TERMS = [
  { names: ["web", "WWW"], definition: "The linked pages of the internet" },
  { names: ["web page"], definition: "One document of the web" },
  { names: ["C++"], definition: "A language" },
  { names: ["授業"], definition: "A lesson" },
];
const found = (root) => Array.from(root.querySelectorAll("vocab-term"), (el) => [el.textContent, el.getAttribute("information")]);

describe("glossary-mount", () => {
  it("explains the first appearance of each term, keeping the page's own case", async () => {
    const root = await fixture(html`<div><p>A Web page is on the web. The WWW, webs and C++ too.</p><p>web</p></div>`);
    const before = root.textContent;
    expect(explain(root, TERMS)).to.equal(3);
    expect(found(root)).to.deep.equal([["Web page", "One document of the web"], ["web", "The linked pages of the internet"], ["C++", "A language"]]);
    expect(root.textContent).to.equal(before);
    expect(explain(root, TERMS), "a second look adds nothing").to.equal(0);
  });

  it("leaves links, headings and code alone, and finds a term inside unspaced text", async () => {
    const root = await fixture(html`<div><h2>web</h2><a href="#x">web</a><code>web</code><p>明日の授業です</p></div>`);
    explain(root, TERMS);
    expect(found(root)).to.deep.equal([["授業", "A lesson"]]);
  });

  it("a definition is text, never markup", async () => {
    const root = await fixture(html`<p>API</p>`);
    explain(root, [{ names: ["API"], definition: '"><img src=x onerror=alert(1)>' }]);
    expect(root.querySelector("img")).to.equal(null);
    expect(root.querySelector("vocab-term").getAttribute("information")).to.contain("<img");
  });

  it("explains each page the front end draws", async () => {
    const theme = await fixture(html`<div><p>One web.</p></div>`);
    globalThis.HAXCMS = { instance: { store: { themeElement: theme, activeId: "a", activeItem: { id: "a" }, editMode: false } } };
    const mount = document.createElement("glossary-mount");
    mount.setAttribute("data-terms", JSON.stringify(TERMS));
    document.body.append(mount);
    await waitUntil(() => found(theme).length === 1);
    const next = document.createElement("p");
    next.textContent = "Another web page.";
    theme.replaceChildren(next);
    await waitUntil(() => found(theme).length === 1 && found(theme)[0][0] === "web page");
    mount.remove();
    delete globalThis.HAXCMS;
  });
});
