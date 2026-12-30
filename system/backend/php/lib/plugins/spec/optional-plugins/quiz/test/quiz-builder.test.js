import { fixture, expect, html, waitUntil } from "@open-wc/testing";
import "../frontend/dist/quiz-builder.js";

const quiz = (more) => ({ uuid: "own", title: "Band saw", description: "", from: "signed-in", fields: [{ name: "f1", type: "radio", label: "Height", help: "", options: ["Low", "High"], points: 1, right: "Low", note: "" }, { name: "f2", type: "checkboxes", label: "Wear", help: "", options: ["Glasses", "Gloves"], points: 1, right: ["Glasses"], note: "" }], passMark: 100, tries: 0, showTries: true, validDays: 0, shuffle: false, opens: "", closes: "", open: true, showOwn: true, showRight: false, showNotes: false, showCorrect: false, showPassed: true, submitLabel: "", passText: "", failText: "", version: 1, next: 3, unanswered: 0, results: 2, passed: 1, ...more });

let quizzes, sent, calls, host;
beforeEach(() => {
  quizzes = [quiz()];
  sent = [{ id: "own:abc123", quiz: "own", account: "abc123", name: "Ada", tries: 2, score: 100, passed: true, passedAt: "2026-12-29T10:00:00.000Z", at: "2026-12-29T10:00:00.000Z", version: 1, status: "Passed", until: "" }, { id: "own:xyz789", quiz: "own", account: "xyz789", name: "xyz789", tries: 1, score: 50, passed: false, passedAt: "", at: "2026-12-28T10:00:00.000Z", version: 1, status: "Not passed", until: "" }];
  calls = [];
  host = {
    query: {},
    setQuery(q) { this.query = q; },
    setUnsaved() {},
    notify() {},
    async call(op, { params, query, body } = {}) {
      calls.push({ op, params, query, body });
      if (op === "quizList") return structuredClone({ quizzes, kept: 2, most: 20000, knowsVisitors: true });
      if (op === "quizGet") return { quiz: quizzes[0], pages: [] };
      if (op === "quizCreate" || op === "quizUpdate") return { quiz: quiz({ ...body, uuid: (params && params.id) || "new" }) };
      if (op === "quizResults") return { quiz: { uuid: "own", title: "Band saw" }, items: structuredClone(sent), total: sent.length, page: 1, pageSize: 25 };
      if (op === "quizResultsDelete") { const before = sent.length; sent = sent.filter((s) => s.account !== body.account && !(body.ids || []).includes(s.id)); return { deleted: before - sent.length }; }
      return {};
    },
  };
});
const make = async () => {
  const el = await fixture(html`<quiz-builder .pluginHost="${host}"></quiz-builder>`);
  await waitUntil(() => el._forms.length);
  await el.updateComplete;
  return el;
};
const button = (el, label) => [...el.shadowRoot.querySelectorAll("button")].find((b) => (b.getAttribute("aria-label") || b.textContent).trim() === label);
const press = async (el, label) => { button(el, label).click(); await waitUntil(() => !el._busy); await el.updateComplete; };
const last = (op) => calls.filter((c) => c.op === op).pop();
const field = (el, label) => [...el.shadowRoot.querySelectorAll("simple-fields-field")].find((f) => f.getAttribute("label") === label);

describe("quiz-builder", () => {
  it("lists quizzes with their results", async () => {
    const el = await make();
    expect(el.shadowRoot.textContent).to.contain("Results: 2");
    await expect(el).shadowDom.to.be.accessible();
  });

  it("saves the correct answers with the questions, and says when one is missing", async () => {
    const el = await make();
    await press(el, "Edit: Band saw");
    await expect(el).shadowDom.to.be.accessible();
    expect(field(el, "Correct answer: Question 1").value).to.equal("Low");
    expect(field(el, "Correct answer: Question 2").value).to.deep.equal(["Glasses"]);
    el._changeQuestion(0, { options: ["Lower", "High"] });
    await el.updateComplete;
    expect(el.shadowRoot.textContent).to.contain("Questions without a correct answer: 1.");
    field(el, "Correct answer: Question 1").dispatchEvent(new CustomEvent("value-changed", { detail: { value: "Lower" } }));
    await el.updateComplete;
    expect(el.shadowRoot.textContent).to.not.contain("Questions without a correct answer");
    await press(el, "Save");
    expect(last("quizUpdate").body.fields.map((f) => f.right)).to.deep.equal(["Lower", ["Glasses"]]);
    // the preview never holds an answer
    expect(JSON.stringify(el._draft.fields)).to.not.contain("right");
  });

  it("starts a question of another kind with no answer, and keeps times in this time zone", async () => {
    const el = await make();
    await press(el, "New");
    await press(el, "Add: Question");
    expect(el._form.fields[0].type).to.equal("radio");
    el._changeQuestion(0, { right: "x" });
    el._changeQuestion(0, { type: "checkboxes" });
    expect(el._form.fields[0].right).to.deep.equal([]);
    await el.updateComplete;
    field(el, "Opens").dispatchEvent(new CustomEvent("value-changed", { detail: { value: "2027-01-15T09:00" } }));
    await el.updateComplete;
    expect(el._form.opens).to.equal(new Date("2027-01-15T09:00").toISOString());
    expect(field(el, "Opens").value).to.equal("2027-01-15T09:00");
  });

  it("shows who took it, and deletes one person's results", async () => {
    const el = await make();
    await press(el, "Results: Band saw");
    await waitUntil(() => !el._sent.loading);
    await el.updateComplete;
    const words = el.shadowRoot.textContent;
    for (const said of ["Ada", "abc123", "Passed", "Not passed", "Score: 50%", "open Who passed in Views"]) expect(words).to.contain(said);
    expect(button(el, "Export CSV")).to.equal(undefined);
    await expect(el).shadowDom.to.be.accessible();
    await press(el, "Delete all from this person: Ada");
    expect(el.shadowRoot.querySelector("[role=alertdialog]").textContent).to.contain("Delete every result Ada has");
    await press(el, "Delete");
    expect(last("quizResultsDelete").body).to.deep.equal({ account: "abc123" });
  });

  it("reads its own words and the ones forms has", async () => {
    const el = document.createElement("quiz-builder");
    document.body.append(el);
    const mine = globalThis.I18NManagerStore.requestAvailability().elements.filter((e) => e.context === el);
    expect(mine.map((e) => e.namespace)).to.deep.equal(["forms", "quiz"]);
    expect(mine[1].keys).to.include("passed");
    el.remove();
  });
});
