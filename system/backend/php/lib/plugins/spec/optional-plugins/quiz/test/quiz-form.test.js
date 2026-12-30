import { fixture, expect, html, waitUntil } from "@open-wc/testing";
import "../frontend/dist/quiz-form.js";

const ID = "aaaaaaaa-0000-4000-8000-00000000000a";
const QUIZ = { uuid: ID, title: "Band <b>saw</b>", description: "", from: "signed-in", sentAs: "Ada", used: 0, passMark: 100, tries: 0, showTries: true, shuffle: false, submitLabel: "", opens: "", closes: "", open: true, ready: true, spent: false, fields: [{ name: "f1", type: "radio", label: "Blade <i>height</i>", help: "", options: ["Low", "High"], points: 1 }, { name: "f2", type: "checkboxes", label: "Wear", help: "Pick all", options: ["Glasses", "Gloves"], points: 2 }, { name: "f3", type: "truefalse", label: "Thumbs first", help: "", points: 1 }, { name: "f4", type: "number", label: "Inches", help: "", points: 1 }] };
const GOOD = { f1: "Low", f2: ["Glasses"], f3: "false", f4: "3" };

let real, asked, answers;
const reply = (status, body) => new Response(JSON.stringify(body), { status, headers: { "content-type": "application/json" } });
beforeEach(() => {
  real = globalThis.fetch;
  asked = [];
  answers = { show: () => reply(200, { quiz: structuredClone(QUIZ) }), answers: () => reply(200, { result: { score: 60, points: 3, of: 5, passed: false, message: "Read it again", showOwn: true, used: 1, spent: false, until: "", questions: [{ name: "f1", right: true, note: "Keep the <b>guard</b> low" }, { name: "f2", right: false, answer: ["Glasses"] }, { name: "f3", right: true }, { name: "f4", right: true }] } }) };
  globalThis.fetch = async (url, init = {}) => {
    const what = String(url).match(/plugins\/quiz\/quizzes\/[^/]+\/(\w+)$/);
    if (!what) return real(url, init);
    asked.push({ what: what[1], body: init.body ? JSON.parse(init.body) : null });
    return answers[what[1]]();
  };
});
afterEach(() => { globalThis.fetch = real; });

const make = async (state = "ready") => {
  const el = await fixture(html`<quiz-form quiz="${ID}"></quiz-form>`);
  await waitUntil(() => el._state === state);
  await el.updateComplete;
  return el;
};
const fill = (el, values) => { for (const q of el._questions) if (q.name in values) el._change(q, values[q.name]); };
const send = async (el) => {
  el.shadowRoot.querySelector("button[type=submit]").click();
  await waitUntil(() => el._state !== "sending" && el._state !== "loading");
  await el.updateComplete;
};
const text = (el) => el.shadowRoot.textContent;

describe("quiz-form", () => {
  it("draws each kind of question as text, names who it is from, and is accessible", async () => {
    const el = await make();
    expect(text(el)).to.contain("Band <b>saw</b>");
    expect(el.shadowRoot.querySelectorAll("simple-fields-field").length).to.equal(4);
    expect(text(el)).to.contain("Passing score (%): 100");
    expect(text(el)).to.contain("Sent as Ada");
    const field = (name) => el.shadowRoot.querySelector(`#${name}`);
    expect(field("f2").getAttribute("type")).to.equal("checkbox");
    expect(field("f3").itemsList.map((o) => o.value)).to.deep.equal(["true", "false"]);
    await expect(el).shadowDom.to.be.accessible();
  });

  it("asks for every answer before it sends", async () => {
    const el = await make();
    fill(el, { f1: "Low", f2: [] });
    await send(el);
    expect(el.shadowRoot.querySelectorAll(".problems li").length).to.equal(3);
    expect(asked.some((a) => a.what === "answers")).to.equal(false);
  });

  it("sends only the answers, then shows how it went with what the server says", async () => {
    const el = await make();
    let told = null;
    el.addEventListener("quiz-form-graded", (e) => { told = e.detail; });
    fill(el, GOOD);
    await send(el);
    expect(asked.find((a) => a.what === "answers").body).to.deep.equal({ values: GOOD });
    expect(told).to.deep.equal({ quiz: ID, passed: false, score: 60 });
    for (const said of ["Not passed", "Score: 60%", "Read it again", "Your answer: False", "Incorrect", "Correct Answer: Glasses", "Keep the <b>guard</b> low"]) expect(text(el)).to.contain(said);
    expect(el.shadowRoot.activeElement.classList.contains("sent")).to.equal(true);
    await expect(el).shadowDom.to.be.accessible();
    el.shadowRoot.querySelector("button.plain").click();
    await waitUntil(() => el._state === "ready");
    await el.updateComplete;
    expect(el._values).to.deep.equal({});
    expect(el.shadowRoot.querySelector("form")).to.not.equal(null);
  });

  it("shows a real pass when someone comes back, and offers no other try after passing", async () => {
    answers.answers = () => reply(200, { result: { score: 100, points: 5, of: 5, passed: true, message: "", showOwn: false, used: 1, spent: false, until: "2027-01-31T12:00:00.000Z", questions: [{ name: "f1" }, { name: "f2" }, { name: "f3" }, { name: "f4" }] } });
    const el = await make();
    fill(el, GOOD);
    await send(el);
    expect(text(el)).to.contain("Good until");
    expect(el.shadowRoot.querySelector("ol")).to.equal(null);
    expect(el.shadowRoot.querySelector("button.plain")).to.equal(null);
    answers.show = () => reply(200, { quiz: { ...structuredClone(QUIZ), tries: 3, used: 1, mine: { status: "Passed", score: 100, passedAt: "2027-01-01T12:00:00.000Z", until: "", used: 1 } } });
    const back = await make();
    expect(back.shadowRoot.querySelector(".kept").textContent).to.contain("Passed");
    expect(text(back)).to.contain("Attempt 2 of 3");
    await expect(back).shadowDom.to.be.accessible();
  });

  it("says why it can't be taken", async () => {
    for (const [change, says] of [[{ signIn: true, fields: [] }, "Sign in to take this quiz."], [{ open: false, fields: [] }, "This quiz is closed."], [{ open: false, opens: "2999-01-01T12:00:00.000Z", fields: [] }, "This quiz opens"], [{ ready: false, fields: [] }, "This quiz is not ready yet."], [{ spent: true, fields: [] }, "You have no attempts left."]]) {
      answers.show = () => reply(200, { quiz: { ...structuredClone(QUIZ), ...change } });
      const el = await make();
      expect(text(el)).to.contain(says);
      expect(el.shadowRoot.querySelector("form")).to.equal(null);
    }
  });

  it("shows how things stand when the server refuses because they changed", async () => {
    const el = await make();
    fill(el, GOOD);
    answers.answers = () => reply(409, { error: "You have no attempts left" });
    answers.show = () => reply(200, { quiz: { ...structuredClone(QUIZ), spent: true, fields: [] } });
    await send(el);
    expect(text(el)).to.contain("You have no attempts left.");
    expect(el.shadowRoot.querySelector("form")).to.equal(null);
  });

  it("keeps every question when it shuffles them", async () => {
    answers.show = () => reply(200, { quiz: { ...structuredClone(QUIZ), shuffle: true } });
    const el = await make();
    expect(el._questions.map((q) => q.name).sort()).to.deep.equal(["f1", "f2", "f3", "f4"]);
  });

  it("reads its own words and the ones forms has", async () => {
    const el = document.createElement("quiz-form");
    document.body.append(el);
    const mine = globalThis.I18NManagerStore.requestAvailability().elements.filter((e) => e.context === el);
    expect(mine.map((e) => e.namespace)).to.deep.equal(["forms", "quiz"]);
    expect(mine[1].keys).to.include("passed");
    el.remove();
  });
});
