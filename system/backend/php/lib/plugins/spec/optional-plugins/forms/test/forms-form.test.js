import { fixture, expect, html, waitUntil } from "@open-wc/testing";
import "../frontend/dist/forms-form.js";
import { firstBits, solve } from "../frontend/dist/check.js";

const ID = "aaaaaaaa-0000-4000-8000-00000000000a";
const FORM = { uuid: ID, title: "Trip <b>1</b>", description: "", from: "contact", submitLabel: "", confirmation: "", open: true, fields: [{ name: "f1", type: "number", label: "Seats", help: "", required: true, min: 1, max: 4 }, { name: "f2", type: "checkbox", label: "I agree", help: "", required: true }] };

let real, asked, answers;
const reply = (status, body) => new Response(JSON.stringify(body), { status, headers: { "content-type": "application/json" } });
beforeEach(() => {
  real = globalThis.fetch;
  asked = [];
  answers = { show: () => reply(200, { form: FORM }), check: () => reply(200, { check: "1.a.b", bits: 4, lasts: 7200000 }), submissions: () => reply(200, { received: true }) };
  globalThis.fetch = async (url, init = {}) => {
    const what = String(url).match(/plugins\/forms\/forms\/[^/]+\/(\w+)$/);
    if (!what) return real(url, init);
    asked.push({ what: what[1], body: init.body ? JSON.parse(init.body) : null });
    return answers[what[1]]();
  };
});
afterEach(() => { globalThis.fetch = real; });

const make = async (state = "ready") => {
  const el = await fixture(html`<forms-form form="${ID}"></forms-form>`);
  await waitUntil(() => el._state === state);
  await el.updateComplete;
  return el;
};
const send = async (el) => {
  el.shadowRoot.querySelector("button[type=submit]").click();
  await waitUntil(() => el._state !== "sending");
  await el.updateComplete;
};
const fill = (el, values) => { for (const q of el._questions) if (q.name in values) el._change(q, values[q.name]); };
const sentTo = () => asked.filter((a) => a.what === "submissions");
const GOOD = { name: "Ada", email: "ada@example.com", f1: "2", f2: true };

describe("the quiet check", () => {
  it("hashes as SHA-256 does, whatever the length", async () => {
    for (const length of [0, 47, 48, 55, 56, 64, 112, 119, 130]) {
      const text = "x".repeat(length);
      const theirs = new DataView(await crypto.subtle.digest("SHA-256", new TextEncoder().encode(`${text}12345`))).getUint32(0);
      expect(firstBits(text, 12345), String(length)).to.equal(theirs);
    }
  });

  it("finds a number, and gives up when it is told to", async () => {
    const found = await solve("abc", 8);
    expect(firstBits("abc:", Number(found.split(":")[1])) >>> 24).to.equal(0);
    expect(await solve("abc", 24, { stopped: true })).to.equal("");
  });
});

describe("forms-form", () => {
  it("draws the form as text and is accessible", async () => {
    const el = await make();
    expect(el.shadowRoot.textContent).to.contain("Trip <b>1</b>");
    expect(el.shadowRoot.querySelectorAll("simple-fields-field").length).to.equal(4);
    await expect(el).shadowDom.to.be.accessible();
    // nothing is asked for until someone starts to fill it in
    expect(asked.map((a) => a.what)).to.deep.equal(["show"]);
  });

  it("names everything that is wrong, sends nothing, and clears each as it is fixed", async () => {
    const el = await make();
    fill(el, { email: "nope", f1: "9" });
    await send(el);
    expect(sentTo()).to.deep.equal([]);
    const box = el.shadowRoot.querySelector(".problems");
    expect(el.shadowRoot.activeElement === box).to.equal(true);
    expect(box.querySelectorAll("li").length).to.equal(4);
    expect(box.textContent).to.contain("Write a number. 1–4");
    await expect(el).shadowDom.to.be.accessible();
    fill(el, GOOD);
    await el.updateComplete;
    expect(el.shadowRoot.querySelector(".problems")).to.equal(null);
  });

  it("sends what was typed, with the check done, and says so", async () => {
    const el = await make();
    let heard = null;
    el.addEventListener("forms-form-sent", (e) => { heard = e.detail; });
    fill(el, GOOD);
    await send(el);
    expect(el._state).to.equal("sent");
    const { body } = sentTo()[0];
    expect(body.values).to.deep.equal({ f1: "2", f2: true });
    expect([body.name, body.email, body.website]).to.deep.equal(["Ada", "ada@example.com", ""]);
    expect(body.check).to.match(/^1\.a\.b:\d+$/);
    expect(heard).to.deep.equal({ form: ID });
    expect(el.shadowRoot.textContent).to.contain("Thank you.");
    await expect(el).shadowDom.to.be.accessible();
  });

  it("gets another check by itself when one ran out", async () => {
    const el = await make();
    let times = 0;
    answers.submissions = () => (times++ ? reply(200, { received: true }) : reply(409, { error: "again", again: true }));
    fill(el, GOOD);
    await send(el);
    expect(el._state).to.equal("sent");
    expect(asked.filter((a) => a.what === "check").length).to.equal(2);
  });

  it("keeps what was typed when it can't be sent", async () => {
    const el = await make();
    answers.submissions = () => { throw new TypeError("offline"); };
    fill(el, GOOD);
    await send(el);
    expect(el._state).to.equal("ready");
    expect(el._values.name).to.equal("Ada");
    expect(el.shadowRoot.querySelector(".problems").textContent).to.contain("Your answers are still here");
    answers.submissions = () => reply(422, { error: "x", problems: { f1: "range" } });
    await send(el);
    expect(el.shadowRoot.querySelectorAll(".problems li").length).to.equal(1);
  });

  it("shows visitors nothing for a form that is gone, and says when one is closed", async () => {
    answers.show = () => reply(404, {});
    const gone = await make("missing");
    expect(gone.shadowRoot.textContent.trim()).to.equal("");
    answers.show = () => reply(200, { form: { ...FORM, open: false, fields: [] } });
    const closed = await make();
    expect(closed.shadowRoot.textContent).to.contain("This form is closed.");
    expect(closed.shadowRoot.querySelector("form")).to.equal(null);
  });

  it("asks an anonymous form's questions only, and says it is anonymous", async () => {
    answers.show = () => reply(200, { form: { ...FORM, from: "anonymous" } });
    const el = await make();
    expect(el.shadowRoot.querySelectorAll("simple-fields-field").length).to.equal(2);
    expect(el.shadowRoot.textContent).to.contain("This form is anonymous.");
    fill(el, GOOD);
    await send(el);
    expect(Object.keys(sentTo()[0].body)).to.not.include.members(["name"]);
  });

  it("says whose name goes with a form from the person signed in, and sends no name itself", async () => {
    answers.show = () => reply(200, { form: { ...FORM, from: "signed-in", sentAs: "$& <i>Ada</i>" } });
    const el = await make();
    expect(el.shadowRoot.querySelectorAll("simple-fields-field").length).to.equal(2);
    expect(el.shadowRoot.textContent).to.contain("Sent as $& <i>Ada</i>");
    await expect(el).shadowDom.to.be.accessible();
    fill(el, GOOD);
    answers.submissions = () => reply(401, { error: "unauthorized", code: "SIGN_IN_REQUIRED" });
    await send(el);
    expect(el.shadowRoot.querySelector(".problems").textContent).to.contain("Sign in to use this form.");
    expect(sentTo()[0].body).to.not.have.any.keys("name", "email", "account");
  });

  it("asks someone nobody knows to sign in, and shows no questions", async () => {
    answers.show = () => reply(200, { form: { ...FORM, from: "signed-in", signIn: true, fields: [] } });
    const el = await make();
    expect(el.shadowRoot.textContent).to.contain("Sign in to use this form.");
    expect(el.shadowRoot.querySelector("form")).to.equal(null);
    await expect(el).shadowDom.to.be.accessible();
  });

  const CAMP = { ...FORM, from: "anonymous", fields: [
    { name: "f1", type: "checkbox", label: "Staying" },
    { name: "f2", type: "step", label: "Your <b>stay</b>", help: "Two to a room", showWhen: { match: "all", rules: [{ field: "f1", test: "is", value: "true" }] } },
    { name: "f3", type: "number", label: "Nights", required: true, min: 1, max: 9 },
    { name: "f4", type: "radio", label: "Room", required: true, options: ["Shared", "Own"], worth: [10, 25.5] },
    { name: "f5", type: "text", label: "Why so long", required: true, showWhen: { match: "any", rules: [{ field: "f3", test: "above", value: "6" }] } },
    { name: "f6", type: "step", label: "Total" },
    { name: "f7", type: "calculation", label: "To pay", formula: "5 + {f1} * {f3} * {f4}", decimals: 2 },
  ] };
  const words = (el) => el.shadowRoot.querySelector(".page").textContent.replace(/\s+/g, " ").trim();
  const press = async (el, label) => {
    [...el.shadowRoot.querySelectorAll("form button")].find((b) => b.textContent.trim() === label).click();
    await el.updateComplete;
    await el.updateComplete;
  };

  it("goes a page at a time, past the ones an answer leaves out, and sends only what was asked", async () => {
    answers.show = () => reply(200, { form: CAMP });
    const el = await make();
    expect(words(el)).to.contain("Page 1 of 2");
    await expect(el).shadowDom.to.be.accessible();
    fill(el, { f1: true });
    await el.updateComplete;
    expect(words(el)).to.contain("Page 1 of 3");
    await press(el, "Next");
    expect(words(el)).to.contain("Your <b>stay</b>").and.to.contain("Page 2 of 3").and.to.contain("Two to a room");
    expect(el.shadowRoot.activeElement.className).to.equal("page");
    await expect(el).shadowDom.to.be.accessible();
    // nothing goes on until this page is in order
    await press(el, "Next");
    expect(el._problems).to.deep.equal({ f3: "required", f4: "required" });
    fill(el, { f3: "8", f4: "Own", f5: "because" });
    await el.updateComplete;
    expect(el.shadowRoot.querySelector("#f5")).to.not.equal(null);
    fill(el, { f3: "2" });
    await el.updateComplete;
    expect(el.shadowRoot.querySelector("#f5")).to.equal(null);
    await press(el, "Next");
    expect(el.shadowRoot.querySelector("output").textContent).to.equal("56");
    await expect(el).shadowDom.to.be.accessible();
    expect(sentTo()).to.deep.equal([]);
    await send(el);
    expect(sentTo()[0].body.values).to.deep.equal({ f1: true, f3: "2", f4: "Own" });
    expect(el._state).to.equal("sent");
  });

  it("goes back without losing anything, and to the page where the server found something wrong", async () => {
    answers.show = () => reply(200, { form: CAMP });
    answers.submissions = () => reply(422, { error: "x", problems: { f3: "range" } });
    const el = await make();
    fill(el, { f1: true, f3: "3", f4: "Shared" });
    await el.updateComplete;
    await press(el, "Next");
    await press(el, "Previous");
    expect(el._values.f3).to.equal("3");
    await press(el, "Next");
    await press(el, "Next");
    await send(el);
    await el.updateComplete;
    expect(words(el)).to.contain("Page 2 of 3");
    expect(el.shadowRoot.querySelector(".problems").textContent).to.contain("Nights");
    // without a stay there is no such page to be on
    fill(el, { f1: false });
    await el.updateComplete;
    expect(words(el)).to.contain("Page 2 of 2");
    expect(el.shadowRoot.querySelector("output").textContent).to.equal("5");
  });
});
