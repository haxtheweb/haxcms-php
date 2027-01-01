import { fixture, expect, html, waitUntil } from "@open-wc/testing";
import "../frontend/dist/forms-builder.js";

const form = (more) => ({ uuid: "own", title: "Mine", description: "", from: "contact", fields: [{ name: "f1", type: "text", label: "First", help: "", required: false }, { name: "f2", type: "radio", label: "Second", help: "", required: true, options: ["A", "B"] }], submitLabel: "", confirmation: "", open: true, keepDays: 0, next: 3, retired: [], submissions: 2, ...more });

let forms, sent, calls, host, knowsVisitors;
beforeEach(() => {
  forms = [form(), form({ uuid: "ship", title: "Contact <b>us</b>", submissions: 0, shipped: { plugin: "forms", title: "Forms" } })];
  sent = [{ id: "s2", at: "2026-12-29T10:00:00.000Z", name: "Ada", email: "ada@example.com", pageTitle: "Trips", values: { f1: "<i>hello</i>", f2: "A" } }, { id: "s1", at: "2026-12-28T10:00:00.000Z", name: "Bo", email: "bo@example.com", pageTitle: "", values: { f2: "B" } }];
  calls = [];
  knowsVisitors = false;
  host = {
    query: {},
    unsaved: false,
    said: [],
    setQuery(q) { this.query = q; },
    setUnsaved(on) { this.unsaved = on; },
    notify(text) { this.said.push(text); },
    async call(op, { params, query, body } = {}) {
      calls.push({ op, params, query, body });
      if (op === "formsList") return structuredClone({ forms, kept: 2, most: 5000, knowsVisitors });
      if (op === "formsGet") return { form: forms.find((f) => f.uuid === params.id), pages: params.id === "own" ? [{ id: "p", title: "Trips" }] : [] };
      if (op === "formsCreate" || op === "formsUpdate") { if (body.title === "Bad") throw new Error("A form needs a title"); return { form: form({ ...body, uuid: (params && params.id) || "new" }) }; }
      if (op === "formsCopy") { const made = form({ ...forms.find((f) => f.uuid === params.id), uuid: "copy", title: body.title, shipped: undefined }); forms.push(made); return { form: made }; }
      if (op === "formsDelete") { forms = forms.filter((f) => f.uuid !== params.id); return {}; }
      if (op === "formsSubmissions") { const items = sent.filter((s) => !query.q || JSON.stringify(s).includes(query.q)); return { form: { uuid: params.id, title: "Mine", from: "contact" }, questions: [{ name: "f1", type: "text", label: "First" }, { name: "f2", type: "radio", label: "Second" }], items, total: items.length, page: 1, pageSize: 25 }; }
      if (op === "formsSubmissionsDelete") { const before = sent.length; sent = sent.filter((s) => !(body.ids || []).includes(s.id) && !(body.email && s.email === body.email) && !(body.account && s.account === body.account)); return { deleted: before - sent.length }; }
      if (op === "formsImport") { if (body.plugin !== "forms") throw new Error("That is not a file of forms"); return { forms: { added: 1, there: 0 }, submissions: { added: 4, there: 0 }, noRoom: 2, refused: [{ title: "Old <b>one</b>", error: "A form needs a title" }] }; }
      return {};
    },
  };
});

async function make() {
  const el = await fixture(html`<forms-builder .pluginHost="${host}"></forms-builder>`);
  await waitUntil(() => el._forms.length);
  await el.updateComplete;
  return el;
}
const button = (el, label) => [...el.shadowRoot.querySelectorAll("button")].find((b) => (b.getAttribute("aria-label") || b.textContent).trim() === label);
const press = async (el, label) => {
  button(el, label).click();
  await waitUntil(() => !el._busy);
  await el.updateComplete;
};
const last = (op) => calls.filter((c) => c.op === op).pop();

describe("forms-builder", () => {
  it("lists every form as text, with the ones that came with a plugin to open and copy only", async () => {
    const el = await make();
    const text = el.shadowRoot.textContent;
    expect(text).to.contain("Contact <b>us</b>");
    expect(text).to.contain("Plugin: Forms");
    expect(text).to.contain("Submissions: 2");
    expect(button(el, "Edit: Contact <b>us</b>")).to.equal(undefined);
    expect(button(el, "Delete: Contact <b>us</b>")).to.equal(undefined);
    await expect(el).shadowDom.to.be.accessible();
  });

  it("changes a question without losing its name, moves it with its button, and saves", async () => {
    const el = await make();
    await press(el, "Edit: Mine");
    await expect(el).shadowDom.to.be.accessible();
    expect(host.unsaved).to.equal(false);
    el._changeQuestion(0, { label: "Reworded" });
    await el.updateComplete;
    expect(host.unsaved).to.equal(true);
    await press(el, "Move down: Question 1");
    await waitUntil(() => el.shadowRoot.activeElement);
    // it is last now, so its Move down is off and focus stays on the question
    expect(el.shadowRoot.activeElement.getAttribute("aria-label")).to.equal("Move up: Question 2");
    await press(el, "Save");
    const { params, body } = last("formsUpdate");
    expect(params.id).to.equal("own");
    expect(body.fields.map((f) => [f.name, f.label])).to.deep.equal([["f2", "Second"], ["f1", "Reworded"]]);
    expect(host.unsaved).to.equal(false);
    expect(host.said).to.deep.equal(["Saved"]);
  });

  it("brings forms in from a file, and says what did not come", async () => {
    const el = await make();
    expect(button(el, "Import")).to.not.equal(undefined);
    await el._import(new File([JSON.stringify({ plugin: "forms", records: { form: [] } })], "forms.json"));
    await el.updateComplete;
    expect(last("formsImport").body.plugin).to.equal("forms");
    expect(host.said).to.deep.equal(["Added 5 items"]);
    expect(el.shadowRoot.querySelector("[role=alert]").textContent).to.equal("There is no room for more submissions. Delete some to make room. Old <b>one</b>: A form needs a title");
    await el._import(new File(["not json"], "forms.json"));
    await el.updateComplete;
    expect(el.shadowRoot.querySelector("[role=alert]").textContent).to.equal("That is not a file of forms");
  });

  it("asks before leaving something unsaved, and shows what the server refuses", async () => {
    const el = await make();
    await press(el, "New");
    el._set({ title: "Bad" });
    await el.updateComplete;
    await press(el, "Save");
    expect(el.shadowRoot.querySelector("[role=alert]").textContent).to.equal("A form needs a title");
    await press(el, "Back to list");
    expect(el.shadowRoot.querySelector("[role=alertdialog]").textContent).to.contain("Discard your unsaved changes?");
    await press(el, "Keep editing");
    expect(el._form.title).to.equal("Bad");
    await press(el, "Back to list");
    await press(el, "Discard");
    expect(el._form).to.equal(null);
    expect(host.unsaved).to.equal(false);
  });

  it("says what goes with a form before deleting it", async () => {
    const el = await make();
    await press(el, "Delete: Mine");
    await waitUntil(() => el.shadowRoot.querySelector("[role=alertdialog]"));
    const ask = el.shadowRoot.querySelector("[role=alertdialog]").textContent;
    expect(ask).to.contain("Its submissions are deleted too: 2.");
    expect(ask).to.contain("Trips");
    expect(last("formsDelete")).to.equal(undefined);
    await press(el, "Delete");
    expect(last("formsDelete").params.id).to.equal("own");
  });

  it("shows submissions as text, finds them, and deletes only what was asked for", async () => {
    const el = await make();
    await press(el, "Submissions: Mine");
    await waitUntil(() => el._sent.items.length === 2);
    await el.updateComplete;
    expect(el.shadowRoot.querySelector(".cards").textContent).to.contain("<i>hello</i>");
    await expect(el).shadowDom.to.be.accessible();
    expect(button(el, "Delete selected (0)").disabled).to.equal(true);
    el._pick("s1", true);
    await el.updateComplete;
    await press(el, "Delete selected (1)");
    expect(last("formsSubmissionsDelete")).to.equal(undefined);
    await press(el, "Delete");
    await waitUntil(() => el._sent.items.length === 1);
    expect(last("formsSubmissionsDelete").body).to.deep.equal({ ids: ["s1"] });
    await press(el, "Delete all from this person: Ada");
    expect(el.shadowRoot.querySelector("[role=alertdialog]").textContent).to.contain("ada@example.com");
    await press(el, "Delete");
    await waitUntil(() => el._sent.items.length === 0);
    expect(last("formsSubmissionsDelete").body).to.deep.equal({ email: "ada@example.com" });
    expect(el.shadowRoot.textContent).to.contain("No results found.");
    el._look("zebra");
    await waitUntil(() => last("formsSubmissions").query.q === "zebra");
  });

  it("offers a form from the person signed in only where the site knows its visitors", async () => {
    const picker = (el) => [...el.shadowRoot.querySelectorAll("simple-fields-field")].find((f) => (f.itemsList || []).some((o) => o.value === "anonymous"));
    const choices = (el) => picker(el).itemsList.map((o) => o.value);
    let el = await make();
    await press(el, "Edit: Mine");
    expect(choices(el)).to.deep.equal(["contact", "anonymous"]);
    knowsVisitors = true;
    host.query = {};
    el = await make();
    await press(el, "Edit: Mine");
    expect(choices(el)).to.deep.equal(["contact", "anonymous", "signed-in"]);
    // one that is already set stays readable where the site stopped knowing them
    knowsVisitors = false;
    host.query = {};
    forms = [form({ from: "signed-in" })];
    el = await make();
    await press(el, "Edit: Mine");
    expect(choices(el)).to.include("signed-in");
  });

  it("deletes everything from one account", async () => {
    sent = [{ id: "s3", at: "2026-12-29T10:00:00.000Z", name: "Ada", account: "abc123", pageTitle: "", values: { f1: "x" } }];
    const el = await make();
    await press(el, "Submissions: Mine");
    expect(el.shadowRoot.textContent).to.contain("abc123");
    await press(el, "Delete all from this person: Ada");
    expect(el.shadowRoot.textContent).to.contain("Delete everything Ada sent");
    await press(el, "Delete");
    expect(last("formsSubmissionsDelete").body).to.deep.equal({ account: "abc123" });
  });

  it("makes pages, conditions and sums, with each question named from the start", async () => {
    const el = await make();
    await press(el, "Edit: Mine");
    // nothing is above the first question, so it has no condition to offer
    expect(el.shadowRoot.querySelectorAll(".question")[0].textContent).to.not.contain("Show");
    await press(el, "Add: Question");
    expect(el._form.fields[2].name).to.equal("f3");
    el._changeQuestion(2, { type: "calculation", label: "Total" });
    await el.updateComplete;
    await el._insert(2, "f2");
    // said in the question's words, kept by its name
    expect(el._form.fields[2].formula).to.equal("{f2}");
    expect(el._formulaShown(el._form.fields[2], 2)).to.equal("{Second}");
    expect(el._formulaKept("{Second} * {nobody} + {First}", 2)).to.equal("{f2} * {nobody} + {First}");
    // a choice can count as something now
    el._changeQuestion(1, { worth: ["3", "4.5"] });
    await press(el, "Add: Question");
    el._changeQuestion(3, { label: "More" });
    await el.updateComplete;
    const show = [...el.shadowRoot.querySelectorAll(".question")[3].querySelectorAll("simple-fields-field")].find((f) => f.label === "Show: Question 4");
    show.dispatchEvent(new CustomEvent("value-changed", { detail: { value: "any" } }));
    await el.updateComplete;
    expect(el._form.fields[3].showWhen).to.deep.equal({ match: "any", rules: [{ field: "f3", test: "filled" }] });
    const pick = async (label, value) => {
      [...el.shadowRoot.querySelectorAll("simple-fields-field")].find((f) => f.label === label).dispatchEvent(new CustomEvent("value-changed", { detail: { value } }));
      await el.updateComplete;
    };
    await pick("Question: Question 4, Show 1", "f2");
    // a group of the other kind, beside the rule
    await press(el, "When all of these are true: Question 4, Show");
    await pick("Question: Question 4, Show 2 1", "f1");
    await press(el, "Add: Question 4, Show 2");
    expect(el._form.fields[3].showWhen.rules[1]).to.deep.equal({ match: "all", rules: [{ field: "f1", test: "filled" }, { field: "f3", test: "filled" }] });
    await expect(el).shadowDom.to.be.accessible();
    expect(el._draft.fields[1].worth).to.deep.equal([3, 4.5]);
    await press(el, "Save");
    const { fields } = last("formsUpdate").body;
    expect(fields[3]).to.deep.include({ name: "f4", showWhen: { match: "any", rules: [{ field: "f2", test: "is", value: "A" }, { match: "all", rules: [{ field: "f1", test: "filled" }, { field: "f3", test: "filled" }] }] } });
    await press(el, "Remove: Question 4, Show 2 2");
    await press(el, "Remove: Question 4, Show 2 1");
    await press(el, "Remove: Question 4, Show 1");
    expect(el._form.fields[3].showWhen).to.equal(undefined);
  });
});
