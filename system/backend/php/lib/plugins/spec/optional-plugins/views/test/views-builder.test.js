import { fixture, expect, html, waitUntil } from "@open-wc/testing";
import "../frontend/dist/views-builder.js";

const FIELDS = [{ name: "title", label: "Title", type: "text" }, { name: "tags", label: "Tags", type: "tags" }, { name: "updated", label: "Updated", type: "date" }, { name: "url", label: "Address", type: "link" }];
const view = (more) => ({ uuid: "own", title: "Mine", description: "", source: "pages", filters: [], sort: "", limit: 5, fields: [], display: "list", search: false, available: true, shipped: null, ...more });
const RECORDS = [{ title: "Glaciers", url: "glaciers", tags: ["Science"], description: "Ice" }];

let views, calls, host;
beforeEach(() => {
  views = [view(), view({ uuid: "ship", title: "Recent <b>pages</b>", shipped: { plugin: "views", title: "Views" } }), view({ uuid: "off", title: "News", source: "gone.posts", available: false })];
  calls = [];
  host = {
    query: {},
    unsaved: false,
    said: [],
    setQuery(q) { this.query = q; },
    setUnsaved(on) { this.unsaved = on; },
    notify(text) { this.said.push(text); },
    async call(op, { params, body } = {}) {
      calls.push({ op, params, body });
      if (op === "viewsList") return structuredClone({ views, sources: [{ id: "pages", title: "Pages", fields: FIELDS }], displays: ["list", "table"] });
      if (op === "viewsGet") return { view: views.find((v) => v.uuid === params.id), pages: params.id === "own" ? [{ title: "Trips", slug: "trips" }] : [] };
      if (op === "viewsPreview") return { view: body, fields: FIELDS, records: RECORDS, total: 1 };
      if (op === "viewsCopy") { const made = view({ ...views.find((v) => v.uuid === params.id), uuid: "copy", title: body.title, shipped: null }); views.push(made); return { view: made }; }
      if (op === "viewsUpdate") { if (body.title === "Taken") throw new Error("Another view has that title"); return { view: view(body) }; }
      if (op === "viewsDelete") { views = views.filter((v) => v.uuid !== params.id); return {}; }
      return {};
    },
  };
});

async function make() {
  const el = await fixture(html`<views-builder .pluginHost="${host}"></views-builder>`);
  await waitUntil(() => el._views.length);
  await el.updateComplete;
  return el;
}
const button = (el, label) => [...el.shadowRoot.querySelectorAll("button")].find((b) => (b.getAttribute("aria-label") || b.textContent).trim() === label);
const press = async (el, label) => {
  button(el, label).click();
  await new Promise((r) => setTimeout(r, 30));
  await el.updateComplete;
};
const last = (op) => calls.filter((c) => c.op === op).pop();

describe("views-builder", () => {
  it("lists every view as text, with the ones that came with a plugin to open and copy only", async () => {
    const el = await make();
    const text = el.shadowRoot.textContent;
    expect(text).to.contain("Recent <b>pages</b>");
    expect(text).to.contain("Plugin: Views");
    expect(text).to.contain("The plugin this view reads from is off.");
    expect(button(el, "Edit: Mine")).to.exist;
    expect(button(el, "Edit: Recent <b>pages</b>")).to.equal(undefined);
    expect(button(el, "Delete: Recent <b>pages</b>")).to.equal(undefined);
    await expect(el).shadowDom.to.be.accessible();
  });

  it("opens a view that came with a plugin read-only, and copies it to change it", async () => {
    const el = await make();
    await press(el, "Open: Recent <b>pages</b>");
    expect(host.query).to.deep.equal({ view: "ship" });
    expect(el.shadowRoot.querySelector(".notice").textContent).to.contain("comes with Views and is read-only");
    expect(button(el, "Save")).to.equal(undefined);
    expect([...el.shadowRoot.querySelectorAll("simple-fields-field")].every((f) => f.hasAttribute("disabled"))).to.equal(true);
    await press(el, "Make a copy: Recent <b>pages</b>");
    expect(last("viewsCopy").body.title).to.equal("Recent <b>pages</b> (copy)");
    expect(el._view.uuid).to.equal("copy");
    expect(button(el, "Save")).to.exist;
  });

  it("asks before leaving changes, saves them, and says what the server refuses", async () => {
    const el = await make();
    await press(el, "Edit: Mine");
    expect(host.unsaved).to.equal(false);
    el._set({ title: "" });
    await el.updateComplete;
    expect(host.unsaved).to.equal(true);
    expect(button(el, "Save").disabled).to.equal(true);
    el._set({ title: "Taken" });
    await el.updateComplete;
    await press(el, "Save");
    expect(el.shadowRoot.querySelector('[role="alert"]').textContent).to.contain("Another view has that title");
    await press(el, "Back to list");
    expect(el._view).to.not.equal(null);
    expect(button(el, "Discard")).to.exist;
    await press(el, "Keep editing");
    el._set({ title: "Ours" });
    await press(el, "Save");
    expect(last("viewsUpdate").body.title).to.equal("Ours");
    expect(host.unsaved).to.equal(false);
    expect(host.said).to.deep.equal(["Saved"]);
  });

  it("previews without a filter that has no value yet", async () => {
    const el = await make();
    await press(el, "Edit: Mine");
    el._addRule();
    await waitUntil(() => el._results && last("viewsPreview").body);
    await new Promise((r) => setTimeout(r, 450));
    expect(el._view.filters.length).to.equal(1);
    expect(last("viewsPreview").body.filters).to.deep.equal([]);
    el._changeRule(0, { value: "ice" });
    await new Promise((r) => setTimeout(r, 450));
    expect(last("viewsPreview").body.filters.length).to.equal(1);
  });

  it("downloads only a view that allows it", async () => {
    const el = await make();
    expect(button(el, "Export CSV: Mine")).to.equal(undefined);
    el._views = el._views.map((v) => ({ ...v, download: true }));
    await el.updateComplete;
    await press(el, "Export CSV: Mine");
    expect(last("viewsDownload").params).to.deep.equal({ id: "own" });
  });

  it("names the pages that show a view before deleting it", async () => {
    const el = await make();
    await press(el, "Delete: Mine");
    const ask = el.shadowRoot.querySelector('[role="alertdialog"]');
    expect(ask.textContent).to.contain("These pages show it, and will have nothing in its place: Trips.");
    expect(calls.some((c) => c.op === "viewsDelete")).to.equal(false);
    await press(el, "Delete");
    expect(last("viewsDelete").params).to.deep.equal({ id: "own" });
    expect(button(el, "Edit: Mine")).to.equal(undefined);
  });

  it("asks for a page title over the screen, and leaves once there is a page", async () => {
    const el = await make();
    const asked = [];
    const real = globalThis.SuperDaemonManager;
    globalThis.SuperDaemonManager = { requestAvailability: () => ({ waveWand: (p) => asked.push(p) }) };
    let hidden = 0;
    const count = () => hidden++;
    globalThis.addEventListener("simple-modal-hide", count);
    await press(el, "Create as new page: Mine");
    expect(asked[0][2].templateContent).to.equal('<site-view view="own"></site-view>');
    expect(hidden).to.equal(0);
    globalThis.dispatchEvent(new CustomEvent("haxcms-create-node"));
    expect(hidden).to.equal(1);
    globalThis.removeEventListener("simple-modal-hide", count);
    globalThis.SuperDaemonManager = real;
  });
});
