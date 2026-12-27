// The SCORM run-time API (1.2 and 2004) inside a course. Copied into every package and loaded first by its pages, so a
// course finds API or API_1484_11 where it looks for it.
//
// The course runs in an origin of its own (a sandboxed frame), so it can reach neither the page around it nor its
// storage. SCORM calls are synchronous and messages are not: what the learner did before arrives in the frame's name,
// which is there before any script runs, and every change is posted to <scorm-player>, which keeps it.
(function () {
  "use strict";
  var MARK = "hax-scorm:";
  var host = window.parent;
  if (String(window.name).indexOf(MARK) !== 0) return; // a frame inside the course, or a page opened on its own
  var boot;
  try { boot = JSON.parse(window.name.slice(MARK.length)); } catch (e) { return; }

  // ---- what a page of its own origin lacks ----
  // Storage and cookies throw in a sandboxed frame. A course that does not expect that gets ones that last as long as
  // the page; progress belongs in the SCORM data anyway.
  function memoryStorage() {
    var kept = new Map();
    return {
      get length() { return kept.size; },
      key: function (i) { return Array.from(kept.keys())[i] || null; },
      getItem: function (k) { return kept.has(String(k)) ? kept.get(String(k)) : null; },
      setItem: function (k, v) { kept.set(String(k), String(v)); },
      removeItem: function (k) { kept.delete(String(k)); },
      clear: function () { kept.clear(); },
    };
  }
  function define(target, name, descriptor) {
    try { Object.defineProperty(target, name, Object.assign({ configurable: true }, descriptor)); } catch (e) { /* the browser keeps its own */ }
  }
  define(window, "localStorage", { value: memoryStorage() });
  define(window, "sessionStorage", { value: memoryStorage() });
  var cookies = new Map();
  define(document, "cookie", {
    get: function () { return Array.from(cookies, function (c) { return c[0] + "=" + c[1]; }).join("; "); },
    set: function (v) { var m = /^\s*([^=;]+)=([^;]*)/.exec(String(v)); if (m) cookies.set(m[1].trim(), m[2]); },
  });

  // ---- the data model ----
  var is2004 = boot.version === "2004";
  var STATUS = is2004 ? "cmi.completion_status" : "cmi.core.lesson_status";
  var SCORE = is2004 ? "cmi.score" : "cmi.core.score";
  var EXIT = is2004 ? "cmi.exit" : "cmi.core.exit";
  var ENTRY = is2004 ? "cmi.entry" : "cmi.core.entry";
  var SESSION = is2004 ? "cmi.session_time" : "cmi.core.session_time";
  var TOTAL = is2004 ? "cmi.total_time" : "cmi.core.total_time";
  var MAX = 1048576; // characters of everything a course keeps, far above what SCORM asks for
  var number = /^-?\d+(\.\d+)?$/;
  var within = function (low, high) { return function (v) { return number.test(v) ? (Number(v) >= low && Number(v) <= high ? 0 : 2) : 1; }; };
  var oneOf = function (list) { return function (v) { return list.indexOf(v) >= 0 ? 0 : 1; }; };
  var like = function (re) { return function (v) { return re.test(v) ? 0 : 1; }; };
  var any = function () { return 0; };
  // r: read only, w: write only, otherwise both. The check answers 0 (fine), 1 (wrong type) or 2 (out of range).
  var ELEMENTS = is2004 ? {
    "cmi._version": "r", "cmi.completion_status": oneOf(["completed", "incomplete", "not attempted", "unknown"]),
    "cmi.success_status": oneOf(["passed", "failed", "unknown"]), "cmi.completion_threshold": "r", "cmi.credit": "r",
    "cmi.entry": "r", "cmi.launch_data": "r", "cmi.learner_id": "r", "cmi.learner_name": "r", "cmi.location": any,
    "cmi.max_time_allowed": "r", "cmi.mode": "r", "cmi.progress_measure": within(0, 1), "cmi.scaled_passing_score": "r",
    "cmi.score._children": "r", "cmi.score.scaled": within(-1, 1), "cmi.score.raw": like(number), "cmi.score.min": like(number),
    "cmi.score.max": like(number), "cmi.suspend_data": any, "cmi.time_limit_action": "r", "cmi.total_time": "r",
    "cmi.learner_preference._children": "r", "cmi.learner_preference.audio_level": like(number), "cmi.learner_preference.language": any,
    "cmi.learner_preference.delivery_speed": like(number), "cmi.learner_preference.audio_captioning": oneOf(["-1", "0", "1"]),
    "cmi.objectives._children": "r", "cmi.interactions._children": "r", "cmi.comments_from_learner._children": "r",
    "cmi.comments_from_lms._children": "r", "adl.nav.request": any,
  } : {
    "cmi.core._children": "r", "cmi.core.student_id": "r", "cmi.core.student_name": "r", "cmi.core.lesson_location": any,
    "cmi.core.credit": "r", "cmi.core.lesson_status": oneOf(["passed", "completed", "failed", "incomplete", "browsed"]),
    "cmi.core.entry": "r", "cmi.core.score._children": "r", "cmi.core.score.raw": within(0, 100), "cmi.core.score.min": within(0, 100),
    "cmi.core.score.max": within(0, 100), "cmi.core.total_time": "r", "cmi.core.lesson_mode": "r", "cmi.suspend_data": any,
    "cmi.launch_data": "r", "cmi.comments": any, "cmi.comments_from_lms": "r", "cmi.student_data._children": "r",
    "cmi.student_data.mastery_score": "r", "cmi.student_data.max_time_allowed": "r", "cmi.student_data.time_limit_action": "r",
    "cmi.student_preference._children": "r", "cmi.student_preference.audio": like(number), "cmi.student_preference.language": any,
    "cmi.student_preference.speed": like(number), "cmi.student_preference.text": like(number), "cmi.objectives._children": "r",
    "cmi.interactions._children": "r",
  };
  var WRITE_ONLY = Object.create(null);
  WRITE_ONLY[EXIT] = is2004 ? oneOf(["time-out", "suspend", "logout", "normal", ""]) : oneOf(["time-out", "suspend", "logout", ""]);
  WRITE_ONLY[SESSION] = is2004 ? like(/^P(?=.)(\d+Y)?(\d+M)?(\d+D)?(T(?=.)(\d+H)?(\d+M)?(\d+(\.\d+)?S)?)?$/) : like(/^\d{2,4}:\d{2}:\d{2}(\.\d{1,2})?$/);
  var LIST = is2004 ? /^cmi\.(objectives|interactions|comments_from_learner)\.(\d+)\.([a-z_]+(?:\.[a-z_0-9]+)*)$/ : /^cmi\.(objectives|interactions)\.(\d+)\.([a-z_]+(?:\.[a-z_0-9]+)*)$/;
  var COUNT = /^(cmi\.[a-z_]+(?:\.\d+\.[a-z_]+)?)\._count$/;

  var FIXED = is2004 ? {
    "cmi._version": "1.0", "cmi.credit": "credit", "cmi.mode": "normal", "cmi.learner_id": "learner", "cmi.learner_name": "Learner",
    "cmi.launch_data": boot.launchData || "", "cmi.scaled_passing_score": boot.mastery || undefined, "cmi.score._children": "scaled,raw,min,max",
    "cmi.learner_preference._children": "audio_level,language,delivery_speed,audio_captioning",
    "cmi.objectives._children": "id,score,success_status,completion_status,progress_measure,description",
    "cmi.interactions._children": "id,type,objectives,timestamp,correct_responses,weighting,learner_response,result,latency,description",
    "cmi.comments_from_learner._children": "comment,location,timestamp", "cmi.comments_from_lms._children": "comment,location,timestamp",
    "cmi.time_limit_action": "continue,no message",
  } : {
    "cmi.core._children": "student_id,student_name,lesson_location,credit,lesson_status,entry,score,total_time,lesson_mode,exit,session_time",
    "cmi.core.score._children": "raw,min,max", "cmi.core.student_id": "learner", "cmi.core.student_name": "Learner", "cmi.core.credit": "credit",
    "cmi.core.lesson_mode": "normal", "cmi.launch_data": boot.launchData || "", "cmi.comments_from_lms": "",
    "cmi.student_data._children": "mastery_score,max_time_allowed,time_limit_action", "cmi.student_data.mastery_score": boot.mastery || "",
    "cmi.student_data.max_time_allowed": "", "cmi.student_data.time_limit_action": "", "cmi.student_preference._children": "audio,language,speed,text",
    "cmi.objectives._children": "id,score,status",
    "cmi.interactions._children": "id,objectives,time,type,correct_responses,weighting,student_response,result,latency",
  };
  var START = is2004 ? { "cmi.completion_status": "unknown", "cmi.success_status": "unknown", "cmi.entry": "ab-initio", "cmi.total_time": "PT0S",
    "cmi.learner_preference.audio_level": "1", "cmi.learner_preference.language": "", "cmi.learner_preference.delivery_speed": "1", "cmi.learner_preference.audio_captioning": "0" }
    : { "cmi.core.lesson_status": "not attempted", "cmi.core.entry": "ab-initio", "cmi.core.total_time": "0000:00:00.00", "cmi.core.lesson_location": "",
      "cmi.core.score.raw": "", "cmi.core.score.min": "", "cmi.core.score.max": "", "cmi.suspend_data": "", "cmi.comments": "",
      "cmi.student_preference.audio": "0", "cmi.student_preference.language": "", "cmi.student_preference.speed": "0", "cmi.student_preference.text": "0" };

  var kept = Object.assign(Object.create(null), START, boot.cmi || {});
  // a course of several pages may start the attempt on each of them, or start on one and end on another
  var phase = boot.phase === "running" ? "running" : "new"; // new, running, ended
  var started = false; // on this page
  var error = 0;

  // ---- errors: one name for both versions ----
  var CODES = is2004
    ? { general: 101, inited: 103, reinit: 104, endBefore: 112, endAfter: 113, getBefore: 122, getAfter: 123, setBefore: 132, setAfter: 133, commitBefore: 142, commitAfter: 143, argument: 201, get: 301, set: 351, unknown: 401, unset: 403, readOnly: 404, writeOnly: 405, type: 406, range: 407 }
    : { general: 101, inited: 101, reinit: 101, endBefore: 301, endAfter: 301, getBefore: 301, getAfter: 301, setBefore: 301, setAfter: 301, commitBefore: 301, commitAfter: 301, argument: 201, get: 201, set: 101, unknown: 201, unset: 0, readOnly: 403, writeOnly: 404, type: 405, range: 405 };
  var MESSAGES = { 0: "No error", 101: "General exception", 103: "Already initialized", 104: "Content instance terminated", 112: "Termination before initialization", 113: "Termination after termination", 122: "Retrieve data before initialization", 123: "Retrieve data after termination", 132: "Store data before initialization", 133: "Store data after termination", 142: "Commit before initialization", 143: "Commit after termination", 201: "Invalid argument", 301: is2004 ? "General get failure" : "Not initialized", 351: "General set failure", 401: "Undefined data model element", 403: is2004 ? "Data model element value not initialized" : "Element is read only", 404: is2004 ? "Data model element is read only" : "Element is write only", 405: is2004 ? "Data model element is write only" : "Incorrect data type", 406: "Data model element type mismatch", 407: "Data model element value out of range" };
  function fail(name, answer) { error = CODES[name]; return answer; }
  function fine(answer) { error = 0; return answer; }

  // ---- time spent ----
  function seconds(t) {
    var m = is2004 ? /^P(?:(\d+)Y)?(?:(\d+)M)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:([\d.]+)S)?)?$/.exec(t) : /^(\d+):(\d+):([\d.]+)$/.exec(t);
    if (!m) return 0;
    if (!is2004) return Number(m[1]) * 3600 + Number(m[2]) * 60 + Number(m[3]);
    return [31536000, 2592000, 86400, 3600, 60, 1].reduce(function (n, size, i) { return n + Number(m[i + 1] || 0) * size; }, 0);
  }
  function spoken(s) {
    var cs = Math.round(s * 100), h = Math.floor(cs / 360000), m = Math.floor(cs / 6000) % 60, rest = (cs % 6000) / 100;
    if (is2004) return "PT" + (h ? h + "H" : "") + (m ? m + "M" : "") + (rest || (!h && !m) ? rest + "S" : "");
    var two = function (n) { return String(n).padStart(2, "0"); };
    return String(Math.min(h, 9999)).padStart(4, "0") + ":" + two(m) + ":" + rest.toFixed(2).padStart(5, "0");
  }

  // ---- telling the player ----
  // What became of it, in the terms of a learner record: done or not, passed or not (null: not said), and the score.
  function outcome() {
    var status = kept[STATUS];
    var passed = is2004 ? kept["cmi.success_status"] : status;
    var n = function (part) { var v = kept[SCORE + "." + part]; return v === undefined || v === "" ? null : Number(v); };
    return {
      complete: is2004 ? status === "completed" : ["completed", "passed", "failed"].indexOf(status) >= 0,
      success: passed === "passed" ? true : passed === "failed" ? false : null,
      score: n("raw") === null && n("scaled") === null ? null : { raw: n("raw"), min: n("min"), max: n("max"), scaled: n("scaled") },
    };
  }
  var waiting = null;
  function tell(event) {
    clearTimeout(waiting);
    waiting = null;
    var state = Object.assign({}, boot, { cmi: Object.assign({}, kept), phase: phase });
    window.name = MARK + JSON.stringify(state); // for the course's next page
    // the player checks which frame a message is from; this frame cannot know who shows it
    if (host !== window) host.postMessage({ haxScorm: event, cmi: state.cmi, phase: phase, outcome: outcome() }, "*");
  }
  function soon() { if (waiting === null) waiting = setTimeout(function () { tell("set"); }, 100); }

  // ---- the calls ----
  function initialize(arg) {
    if (arg !== undefined && String(arg) !== "") return fail("argument", "false");
    if (started) return fail(phase === "ended" ? "reinit" : "inited", "false");
    started = true;
    phase = "running";
    tell("start");
    return fine("true");
  }
  function terminate(arg) {
    if (arg !== undefined && String(arg) !== "") return fail("argument", "false");
    if (phase !== "running") return fail(phase === "new" ? "endBefore" : "endAfter", "false");
    var suspended = kept[EXIT] === "suspend";
    // a course that never says how it went is done when it ends
    if (!suspended && (is2004 ? kept[STATUS] === "unknown" : kept[STATUS] === "not attempted")) kept[STATUS] = "completed";
    var o = outcome();
    if (boot.mastery && o.score) {
      // the package names a passing score, so the score decides, as both versions ask of the platform
      if (is2004 && o.score.scaled !== null) kept["cmi.success_status"] = o.score.scaled >= Number(boot.mastery) ? "passed" : "failed";
      if (!is2004 && o.complete && o.score.raw !== null) kept[STATUS] = o.score.raw >= Number(boot.mastery) ? "passed" : "failed";
    }
    kept[TOTAL] = spoken(seconds(kept[TOTAL]) + seconds(kept[SESSION] || ""));
    kept[ENTRY] = suspended ? "resume" : "";
    delete kept[EXIT];
    delete kept[SESSION];
    if (!suspended) Object.keys(kept).forEach(function (k) { if (k.indexOf("cmi.interactions.") === 0) delete kept[k]; });
    phase = "ended";
    tell("finish");
    return fine("true");
  }
  function count(list) {
    var top = -1, from = list + ".";
    Object.keys(kept).forEach(function (k) { if (k.indexOf(from) === 0) { var n = parseInt(k.slice(from.length), 10); if (n > top) top = n; } });
    return top + 1;
  }
  function getValue(name) {
    name = String(name);
    if (phase !== "running") return fail(phase === "new" ? "getBefore" : "getAfter", "");
    if (WRITE_ONLY[name]) return fail("writeOnly", "");
    var m = COUNT.exec(name);
    if (m) return fine(String(count(m[1])));
    if (!Object.hasOwn(ELEMENTS, name) && !LIST.test(name)) return fail("unknown", "");
    if (!is2004 && name.indexOf("cmi.interactions.") === 0) return fail("writeOnly", "");
    var v = FIXED[name] !== undefined ? FIXED[name] : kept[name];
    return v === undefined ? fail("unset", "") : fine(String(v));
  }
  function setValue(name, value) {
    name = String(name);
    value = String(value === undefined || value === null ? "" : value);
    if (phase !== "running") return fail(phase === "new" ? "setBefore" : "setAfter", "false");
    var m = LIST.exec(name);
    var rule = WRITE_ONLY[name] || (Object.hasOwn(ELEMENTS, name) ? ELEMENTS[name] : m ? any : null);
    if (rule === "r" || COUNT.test(name)) return fail("readOnly", "false");
    if (!rule) return fail("unknown", "false");
    if (m && Number(m[2]) > count("cmi." + m[1])) return fail(is2004 ? "set" : "argument", "false");
    var wrong = rule(value);
    if (wrong) return fail(wrong === 2 ? "range" : "type", "false");
    if (value.length > MAX) return fail("set", "false");
    kept[name] = value;
    soon();
    return fine("true");
  }
  function commit(arg) {
    if (arg !== undefined && String(arg) !== "") return fail("argument", "false");
    if (phase !== "running") return fail(phase === "new" ? "commitBefore" : "commitAfter", "false");
    tell("commit");
    return fine("true");
  }
  var lastError = function () { return String(error); };
  var errorString = function (code) { return MESSAGES[Number(code)] || ""; };
  var diagnostic = function (code) { return errorString(code === "" || code === undefined ? error : code); };

  var api = is2004
    ? { version: "1.0", Initialize: initialize, Terminate: terminate, GetValue: getValue, SetValue: setValue, Commit: commit, GetLastError: lastError, GetErrorString: errorString, GetDiagnostic: diagnostic }
    : { version: "3.4", LMSInitialize: initialize, LMSFinish: terminate, LMSGetValue: getValue, LMSSetValue: setValue, LMSCommit: commit, LMSGetLastError: lastError, LMSGetErrorString: errorString, LMSGetDiagnostic: diagnostic };
  var key = is2004 ? "API_1484_11" : "API";
  window[key] = api;
  // Courses look for the API in the windows above theirs, some of them only there, and reading anything of the real one
  // throws. They get one that holds the API and has nothing above it.
  var above = {};
  above[key] = api;
  above.parent = above;
  above.top = above;
  above.opener = null;
  above.document = document;
  above.location = window.location;
  above.postMessage = function () {};
  define(window, "parent", { value: above, writable: true });

  // a course closed without saying goodbye keeps what it had said so far
  window.addEventListener("pagehide", function () { if (waiting !== null) tell("set"); });
  tell("ready");
})();
