// The SCORM API courses get (data/hax-scorm-api.js), run the way a page of a course runs it: as the first script, in a
// window whose real parent throws when it is read.
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";

const SOURCE = readFileSync(new URL("../../data/hax-scorm-api.js", import.meta.url), "utf8");

function page(boot, name = `hax-scorm:${JSON.stringify(boot)}`) {
  const sent = [];
  const real = new Proxy({}, { get: (t, k) => { if (k === "postMessage") return (m) => sent.push(structuredClone(m)); throw new Error(`SecurityError: ${String(k)}`); } });
  const listeners = {};
  const window = { name, parent: real, opener: null, location: { href: "x" }, addEventListener: (n, f) => { listeners[n] = f; } };
  Object.defineProperty(window, "localStorage", { configurable: true, get() { throw new Error("SecurityError"); } });
  const context = vm.createContext({ window, document: {}, setTimeout: () => 1, clearTimeout: () => {} });
  vm.runInContext(SOURCE, context);
  return { window, sent, listeners, last: () => sent.at(-1), next: () => page(null, window.name) };
}
const ok = (api, name) => assert.equal(api[name](), "true", name);

test("1.2: a first visit, a place kept, and the next visit", () => {
  const p = page({ version: "1.2", mastery: "", launchData: "a=1", cmi: {} });
  const api = p.window.API;
  assert.equal(p.window.API_1484_11, undefined);
  assert.equal(api.LMSGetValue("cmi.core.entry"), "");
  assert.equal(api.LMSGetLastError(), "301", "nothing before it starts");
  assert.equal(api.LMSInitialize(""), "true");
  assert.equal(api.LMSInitialize(""), "false");
  assert.equal(api.LMSGetValue("cmi.core.entry"), "ab-initio");
  assert.equal(api.LMSGetValue("cmi.core.lesson_status"), "not attempted");
  assert.equal(api.LMSGetValue("cmi.launch_data"), "a=1");
  assert.equal(api.LMSSetValue("cmi.core.lesson_status", "incomplete"), "true");
  assert.equal(api.LMSSetValue("cmi.core.lesson_location", "7"), "true");
  assert.equal(api.LMSSetValue("cmi.core.session_time", "00:10:30.5"), "true");
  assert.equal(api.LMSSetValue("cmi.core.exit", "suspend"), "true");
  ok(api, "LMSCommit");
  assert.equal(p.last().haxScorm, "commit");
  assert.equal(p.last().outcome.complete, false);
  ok(api, "LMSFinish");
  const { cmi } = p.last();
  assert.equal(cmi["cmi.core.total_time"], "0000:10:30.50");
  assert.equal(cmi["cmi.core.exit"], undefined);

  const again = page({ version: "1.2", cmi }).window.API;
  again.LMSInitialize("");
  assert.equal(again.LMSGetValue("cmi.core.entry"), "resume");
  assert.equal(again.LMSGetValue("cmi.core.lesson_location"), "7");
  again.LMSSetValue("cmi.core.session_time", "01:00:00");
  again.LMSFinish("");
});

test("1.2: what is refused, and why", () => {
  const api = page({ version: "1.2", cmi: {} }).window.API;
  api.LMSInitialize("");
  for (const [name, value, code] of [
    ["cmi.core.student_name", "x", "403"],
    ["cmi.core.lesson_status", "great", "405"],
    ["cmi.core.score.raw", "101", "405"],
    ["cmi.core.score.raw", "ten", "405"],
    ["cmi.core.session_time", "5 min", "405"],
    ["cmi.nothing", "x", "201"],
    ["cmi.objectives._count", "3", "403"],
    ["cmi.objectives.2.id", "x", "201"],
    ["__proto__", "x", "201"],
  ]) {
    assert.equal(api.LMSSetValue(name, value), "false", name);
    assert.equal(api.LMSGetLastError(), code, name);
    assert.notEqual(api.LMSGetErrorString(code), "", code);
  }
  assert.equal(api.LMSGetValue("cmi.core.exit"), "");
  assert.equal(api.LMSGetLastError(), "404");
  assert.equal(api.LMSSetValue("cmi.objectives.0.id", "a"), "true");
  assert.equal(api.LMSSetValue("cmi.interactions.0.correct_responses.0.pattern", "b"), "true");
  assert.equal(api.LMSGetValue("cmi.objectives._count"), "1");
  assert.equal(api.LMSGetValue("cmi.interactions.0.correct_responses._count"), "1");
  assert.equal(api.LMSGetLastError(), "0");
});

test("the package's passing score decides", () => {
  for (const [raw, want] of [["79", false], ["80", true]]) {
    const p = page({ version: "1.2", mastery: "80", cmi: {} });
    p.window.API.LMSInitialize("");
    p.window.API.LMSSetValue("cmi.core.score.raw", raw);
    p.window.API.LMSSetValue("cmi.core.lesson_status", "completed");
    p.window.API.LMSFinish("");
    assert.deepEqual(p.last().outcome, { complete: true, success: want, score: { raw: Number(raw), min: null, max: null, scaled: null } });
  }
  const p = page({ version: "2004", mastery: "0.7", cmi: {} });
  const api = p.window.API_1484_11;
  api.Initialize("");
  assert.equal(api.GetValue("cmi.scaled_passing_score"), "0.7");
  api.SetValue("cmi.score.scaled", "0.65");
  api.SetValue("cmi.completion_status", "completed");
  api.Terminate("");
  assert.equal(p.last().outcome.success, false);
});

test("2004: values, errors and time", () => {
  const p = page({ version: "2004", cmi: {} });
  assert.equal(p.window.API, undefined);
  const api = p.window.API_1484_11;
  assert.equal(api.GetValue("cmi.mode"), "");
  assert.equal(api.GetLastError(), "122");
  api.Initialize("");
  assert.equal(api.GetValue("cmi.completion_status"), "unknown");
  assert.equal(api.GetValue("cmi.location"), "");
  assert.equal(api.GetLastError(), "403", "not set yet");
  assert.equal(api.SetValue("cmi.score.scaled", "1.5"), "false");
  assert.equal(api.GetLastError(), "407");
  assert.equal(api.SetValue("cmi.session_time", "PT1H2M3.5S"), "true");
  assert.equal(api.SetValue("cmi.session_time", "P"), "false");
  assert.equal(api.SetValue("cmi.interactions.0.learner_response", "a"), "true");
  assert.equal(api.GetValue("cmi.interactions.0.learner_response"), "a");
  api.Terminate("");
  assert.equal(p.last().cmi["cmi.total_time"], "PT1H2M3.5S");
  assert.equal(p.last().outcome.complete, true, "a course that never says is done when it ends");
  assert.equal(p.last().cmi["cmi.interactions.0.learner_response"], undefined);
  assert.equal(api.SetValue("cmi.location", "x"), "false");
  assert.equal(api.GetLastError(), "133");
});

test("courses find the API above them, and never the real page", () => {
  const { window } = page({ version: "2004", cmi: {} });
  // the search the SCORM 2004 documentation gives
  const scan = (win) => { let n = 0; while (!win.API_1484_11 && win.parent && win.parent !== win) { if (++n > 500) return null; win = win.parent; } return win.API_1484_11; };
  assert.equal(scan(window.parent), window.API_1484_11);
  assert.equal(window.parent.parent, window.parent);
  assert.doesNotThrow(() => window.parent.document);
  window.localStorage.setItem("a", 1);
  assert.equal(window.localStorage.getItem("a"), "1");
});

test("a course of several pages goes on where the page before it was", () => {
  const one = page({ version: "1.2", cmi: {} });
  one.window.API.LMSInitialize("");
  one.window.API.LMSSetValue("cmi.core.lesson_location", "2");
  one.window.API.LMSCommit("");
  const two = one.next();
  assert.equal(two.window.API.LMSGetValue("cmi.core.lesson_location"), "2", "it need not start again");
  assert.equal(two.window.API.LMSInitialize(""), "true", "and it may");
  two.window.API.LMSFinish("");
  assert.equal(two.next().window.API.LMSInitialize(""), "true", "a page after the end starts a new session");
});

test("a frame inside a course, or a page on its own, is left as it is", () => {
  const { window, sent } = page(null, "menu");
  assert.equal(window.API, undefined);
  assert.equal(sent.length, 0);
});
