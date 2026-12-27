import { fixture, expect, html, oneEvent, waitUntil } from "@open-wc/testing";
import { packagesAt } from "../frontend/dist/scorm-player.js";
import { createAddCourseProgram } from "../frontend/dist/add-course-program.js";

// the one the player made: importing it here would load a second copy
const UserScaffoldInstance = globalThis.UserScaffold.requestAvailability();
const ID = "a26b58a72cbb";
const ABOUT = { id: ID, title: "<b>Fume hoods</b>", version: "1.2", launch: "lesson/start here.html", query: "?lang=en", hash: "20c743611977", mastery: "80", launchData: "" };
const KEY = `scormCourse:${ID}:${ABOUT.hash}`;

let real, about, headers, status, asked;
beforeEach(() => {
  real = globalThis.fetch;
  about = ABOUT;
  headers = {};
  status = 200;
  asked = [];
  UserScaffoldInstance.deleteMemory(KEY, "long");
  globalThis.fetch = async (url, options = {}) => {
    const at = String(url);
    if (at.endsWith("/hax-scorm.json")) return about ? new Response(JSON.stringify(about)) : new Response("", { status: 404 });
    if (at.includes(`/${ID}/lesson/`)) { asked.push([options.method, at]); return new Response(null, { status, headers }); }
    return real(url, options);
  };
});
afterEach(() => { globalThis.fetch = real; UserScaffoldInstance.deleteMemory(KEY, "long"); });

const $ = (el, sel) => el.shadowRoot.querySelector(sel);
const text = (el, sel) => $(el, sel).textContent.replace(/\s+/g, " ").trim();
async function make(more = {}) {
  const el = await fixture(html`<scorm-player course="${more.course ?? ID}"></scorm-player>`);
  await waitUntil(() => el._about || el._problem || !el.course);
  await el.updateComplete;
  return el;
}
async function playing() {
  const el = await make();
  $(el, ".go").click();
  await waitUntil(() => $(el, "iframe"));
  return el;
}
/** The course says something; from another window when `source` is given. */
function says(el, haxScorm, data = {}, source = $(el, "iframe").contentWindow) {
  globalThis.dispatchEvent(new MessageEvent("message", { source, data: { haxScorm, cmi: { "cmi.core.lesson_location": "3" }, phase: "running", outcome: { complete: false, success: null, score: null }, ...data } }));
}
const done = (raw, success = true) => ({ phase: "ended", outcome: { complete: true, success, score: { raw, min: null, max: null, scaled: null } } });

describe("scorm-player", () => {
  it("shows the course by its title, as text, and loads nothing until Start", async () => {
    const el = await make();
    expect(text(el, "#hdr")).to.contain("<b>Fume hoods</b>");
    expect(text(el, ".go")).to.equal("Start");
    expect(text(el, ".status")).to.equal("Not started");
    expect($(el, "iframe")).to.equal(null);
    expect(asked).to.have.length(0);
    await expect(el).shadowDom.to.be.accessible();
  });

  it("plays it in a frame of its own origin, named with what the learner did", async () => {
    UserScaffoldInstance.writeMemory(KEY, { cmi: { "cmi.core.lesson_location": "2" }, outcome: { complete: false, success: null, score: null } }, "long");
    const el = await make();
    expect(text(el, ".go")).to.equal("Resume");
    $(el, ".go").click();
    await waitUntil(() => $(el, "iframe"));
    const frame = $(el, "iframe");
    expect(frame.getAttribute("sandbox")).to.contain("allow-scripts");
    expect(frame.getAttribute("sandbox")).to.not.contain("allow-same-origin");
    expect(frame.getAttribute("sandbox")).to.not.contain("allow-top-navigation");
    expect(frame.src).to.match(/\/lesson\/start%20here\.html\?lang=en$/);
    expect(frame.title).to.equal("<b>Fume hoods</b>");
    const boot = JSON.parse(frame.name.replace(/^hax-scorm:/, ""));
    expect(boot).to.deep.equal({ version: "1.2", mastery: "80", launchData: "", cmi: { "cmi.core.lesson_location": "2" } });
  });

  it("keeps what the course says, and tells the page when it starts and when it is done", async () => {
    const el = await playing();
    setTimeout(() => says(el, "start"));
    const started = await oneEvent(el, "user-engagement");
    expect(started.detail.activityDisplay).to.equal("attempted");
    says(el, "set");
    expect(UserScaffoldInstance.readMemory(KEY).cmi).to.deep.equal({ "cmi.core.lesson_location": "3" });
    await el.updateComplete;
    expect(text(el, ".status")).to.equal("In progress");
    setTimeout(() => says(el, "finish", done(90)));
    const finished = await oneEvent(el, "user-engagement");
    expect(finished.detail.activityDisplay).to.equal("completed");
    expect(finished.detail.statement.result).to.deep.equal({ success: true, completion: true, score: { raw: 90, min: 0, max: 100, scaled: 0.9 } });
    await el.updateComplete;
    expect(text(el, ".status")).to.equal("Passed · Score: 90%");
  });

  it("says done once, and again only for another result", async () => {
    const el = await playing();
    const heard = [];
    el.addEventListener("user-engagement", (e) => heard.push(e.detail.activityDisplay));
    says(el, "start");
    says(el, "finish", done(40, false));
    says(el, "commit", done(40, false));
    says(el, "finish", done(85));
    expect(heard).to.deep.equal(["attempted", "completed", "completed"]);
  });

  it("listens to its own course only, and takes only plain values", async () => {
    const el = await playing();
    says(el, "set", {}, globalThis);
    says(el, "set", {}, null);
    expect(UserScaffoldInstance.readMemory(KEY)).to.equal(null);
    says(el, "set", { cmi: { "cmi.suspend_data": "a", "cmi.x": { evil: 1 }, other: "b" }, outcome: { complete: "yes", score: { raw: "<b>" } } });
    const kept = UserScaffoldInstance.readMemory(KEY);
    expect(kept.cmi).to.deep.equal({ "cmi.suspend_data": "a" });
    expect(kept.outcome.complete).to.equal(false);
    expect(kept.outcome.score.raw).to.equal(null);
  });

  it("asks before starting over, with the safe answer in focus", async () => {
    const el = await playing();
    says(el, "set");
    await el.updateComplete;
    [...el.shadowRoot.querySelectorAll(".ddd-block-action")].find((b) => b.textContent.includes("Start over")).click();
    await waitUntil(() => el.shadowRoot.activeElement && el.shadowRoot.activeElement.id === "keep");
    expect(UserScaffoldInstance.readMemory(KEY)).to.not.equal(null);
    await expect(el).shadowDom.to.be.accessible();
    $(el, ".go.plain").click();
    await waitUntil(() => $(el, "iframe"));
    expect(UserScaffoldInstance.readMemory(KEY)).to.equal(null);
    expect(JSON.parse($(el, "iframe").name.slice(10)).cmi).to.deep.equal({});
  });

  it("says so when a course is gone, or when the server only offers its pages as downloads", async () => {
    about = null;
    expect(text(await make(), ".cover")).to.equal("This course is not available.");
    expect(text(await make({ course: "../../x" }), ".cover")).to.equal("This course is not available.");
    about = ABOUT;
    for (const h of [{ "content-disposition": "attachment" }, { "content-security-policy": "default-src 'self', sandbox" }]) {
      headers = h;
      const el = await make();
      $(el, ".go").click();
      await waitUntil(() => el._problem);
      await el.updateComplete;
      expect(text(el, ".cover")).to.contain("does not let courses run");
      expect($(el, "iframe")).to.equal(null);
    }
  });

  it("never plays while the page is edited, and forgets when progress is cleared", async () => {
    const el = await playing();
    says(el, "set");
    el.haxeditModeChanged(true);
    await el.updateComplete;
    expect($(el, "iframe")).to.equal(null);
    expect(text(el, ".cover")).to.contain("when you are done editing");
    el.haxeditModeChanged(false);
    globalThis.dispatchEvent(new CustomEvent("learner-progress-cleared"));
    await el.updateComplete;
    expect(text(el, ".go")).to.equal("Start");
    expect(UserScaffoldInstance.readMemory(KEY)).to.equal(null);
  });

  it("finds the packages from where it was loaded: a live site, a static copy", () => {
    expect(packagesAt("https://x.edu/sites/a/x/api/v1/plugins/scorm/assets/scorm-player.js?v=1")).to.equal("https://x.edu/sites/a/x/api/v1/plugins/scorm/unpacked/");
    expect(packagesAt("https://x.github.io/a/files/haxcms-managed/plugins/scorm/scorm-player.js")).to.equal("https://x.github.io/a/files/haxcms-managed/packages/scorm/");
  });
});

describe("Add SCORM course", () => {
  const items = [{ id: ID, title: "Fume hoods", version: "1.2", source: "hoods.zip" }, { id: "b", title: "Knots", version: "2004", source: "k.zip" }];
  it("lists the site's courses and narrows them; an editor that cannot upload is not offered it", async () => {
    const run = createAddCourseProgram({ call: async () => ({ items }), upload: async () => ({}) });
    expect((await run("")).map((r) => r.title)).to.deep.equal(["Upload a SCORM package (.zip)", "Fume hoods", "Knots"]);
    const [row] = (await run("HOODS")).slice(1);
    expect(row.value).to.deep.equal({ value: "scorm-player", eventName: "insert-tag", properties: { course: ID, heading: "Fume hoods" } });
    expect(await createAddCourseProgram({ call: async () => ({ items: [] }) })("")).to.deep.equal([]);
  });

  it("uploads, unpacks and places a package, and says what went wrong", async () => {
    const calls = [];
    let fail = false;
    const run = createAddCourseProgram({
      upload: async (f) => { calls.push(f.name); return { path: "files/hoods.zip" }; },
      call: async (route, opts) => { calls.push([route, opts && opts.body]); if (fail) throw new Error("This package has 2 lessons"); return opts ? { ...items[0], warnings: ["1 file was left out"] } : { items: [] }; },
    });
    const said = [];
    const hear = (e) => said.push(e.detail.text);
    globalThis.addEventListener("haxcms-toast-show", hear);
    const { target } = (await run(""))[0].value;
    // the editor reads what the event came from, so it must be an element
    let from = "";
    globalThis.addEventListener("hax-super-daemon-insert-tag", (e) => { from = e.composedPath()[0].tagName; }, { once: true });
    setTimeout(() => target.add(new File(["x"], "hoods.zip")));
    const placed = await oneEvent(globalThis, "hax-super-daemon-insert-tag");
    expect(placed.detail.properties.course).to.equal(ID);
    expect(from).to.equal("BODY");
    expect(calls.slice(1)).to.deep.equal(["hoods.zip", ["courses", { file: "files/hoods.zip" }]]);
    await waitUntil(() => said.length === 2);
    expect(said[1]).to.equal("Fume hoods is on the page. 1 file was left out");
    fail = true;
    expect(await target.add(new File(["x"], "hoods.zip"))).to.equal(null);
    expect(said.at(-1)).to.equal("This package has 2 lessons");
    globalThis.removeEventListener("haxcms-toast-show", hear);
  });
});
