#!/usr/bin/env node
// Compares the traces two engines recorded for the same cases (spec/06, Comparing engines in CI).
// Usage: node scripts/trace-diff.mjs <a.ndjson> <b.ndjson> [--flow] [--json] [--summary <markdown file>]
// Pairs traces by <case>.<n> (the id harness/trace-export.mjs gives them, before the @engine label) and compares their
// events with ms and waitedMs left out, the way hook-106 and hook-107 compare a trace across runtimes; traceInfo
// (haxcms, caller, actor) names the engine and is never compared. --flow compares what hook-106 compares between a
// backend with real files and the reference instead: every hook with its result and plugins, and the other events as
// kind, lock and scope with repeats in a row folded, so file names and how many files one save writes may differ
// (spec/06, Same in both backends). For each pair that differs it reports the first
// event that does not match. Exits 1 when any pair differs. A trace in one file only is listed but does not fail: a
// case can be for one runtime only (runtimes: [nodejs]), and then only that engine ran it.
import { readFileSync, appendFileSync } from "node:fs";
import { basename, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const TIMING = ["ms", "waitedMs"];

// a trace's pairing key and its engine label: "<case>.<n>@<label>"
export function splitId(id) {
  const s = String(id);
  const at = s.lastIndexOf("@");
  return at > 0 ? { key: s.slice(0, at), label: s.slice(at + 1) } : { key: s, label: "" };
}

export function readTraces(file) {
  const out = new Map();
  let label = "";
  readFileSync(file, "utf8").split("\n").forEach((line, i) => {
    if (!line.trim()) return;
    let t;
    try { t = JSON.parse(line); } catch { throw new Error(`${file}:${i + 1}: not JSON`); }
    if (!t || t.format !== 1 || !Array.isArray(t.events)) throw new Error(`${file}:${i + 1}: not a format 1 trace line`);
    const id = splitId(t.trace);
    label = label || id.label;
    out.set(id.key, t);
  });
  return { traces: out, label: label || basename(file) };
}

const strip = (e) => Object.fromEntries(Object.entries(e || {}).filter(([k]) => !TIMING.includes(k)).sort(([x], [y]) => (x < y ? -1 : x > y ? 1 : 0)));
const show = (e) => JSON.stringify(strip(e));

// the flow of a trace: hooks as they fired, and everything else as kind, lock and scope, repeats in a row folded
export function flowOf(events) {
  const out = [];
  for (const e of events) {
    const step = e.kind === "hook"
      ? ["hook", e.hook, e.result || "ok", (e.plugins || []).join(",")].join(" ").trimEnd()
      : [e.kind, e.lock, e.scope, e.result && e.result !== "ok" ? `(${e.result})` : null, e.kind === "response" ? e.status : null].filter((x) => x !== undefined && x !== null && x !== "").join(" ");
    if (e.kind === "hook" || out[out.length - 1] !== step) out.push(step);
  }
  return out;
}

// the first place two traces part, or null when their events match
export function firstDifference(a, b, { flow = false } = {}) {
  if ((a.origin ?? null) !== (b.origin ?? null)) return { at: "origin", a: a.origin ?? null, b: b.origin ?? null };
  const left = flow ? flowOf(a.events) : a.events.map(show);
  const right = flow ? flowOf(b.events) : b.events.map(show);
  const n = Math.max(left.length, right.length);
  for (let i = 0; i < n; i++) {
    const x = left[i] ?? "(nothing)", y = right[i] ?? "(nothing)";
    if (x !== y) return { at: flow ? `step ${i}` : `event ${i}`, a: x, b: y };
  }
  return null;
}

export function compare(left, right, { flow = false } = {}) {
  const keys = [...new Set([...left.traces.keys(), ...right.traces.keys()])].sort();
  const report = { a: left.label, b: right.label, compared: 0, same: 0, differ: [], onlyIn: [] };
  for (const k of keys) {
    const a = left.traces.get(k), b = right.traces.get(k);
    if (!a || !b) { report.onlyIn.push({ trace: k, in: a ? left.label : right.label }); continue; }
    report.compared++;
    const d = firstDifference(a, b, { flow });
    if (d) report.differ.push({ trace: k, ...d });
    else report.same++;
  }
  return report;
}

const isMain = Boolean(process.argv[1]) && resolve(process.argv[1]) === fileURLToPath(import.meta.url);
if (isMain) {
  const args = process.argv.slice(2);
  const files = args.filter((a, i) => !a.startsWith("--") && args[i - 1] !== "--summary");
  if (files.length !== 2) {
    console.error("usage: trace-diff.mjs <a.ndjson> <b.ndjson> [--flow] [--json] [--summary <file>]");
    process.exit(2);
  }
  const summaryFile = args.includes("--summary") ? args[args.indexOf("--summary") + 1] : null;
  const flowOnly = args.includes("--flow");
  const report = compare(readTraces(files[0]), readTraces(files[1]), { flow: flowOnly });
  const bad = report.differ.length;
  if (args.includes("--json")) console.log(JSON.stringify(report, null, 2));
  else {
    for (const d of report.differ) console.log(`DIFF ${d.trace} at ${d.at}\n      ${report.a}: ${d.a}\n      ${report.b}: ${d.b}`);
    for (const o of report.onlyIn) console.log(`only ${o.trace} in ${o.in}`);
    console.log(`${bad ? "FAIL" : "ok  "} traces${flowOnly ? " (flow)" : ""}: ${report.same}/${report.compared} match between ${report.a} and ${report.b}${report.onlyIn.length ? `, ${report.onlyIn.length} in one only` : ""}`);
  }
  if (summaryFile) {
    const rows = report.differ.map((d) => `| \`${d.trace}\` | ${d.at} | \`${String(d.a).slice(0, 120)}\` | \`${String(d.b).slice(0, 120)}\` |`);
    appendFileSync(summaryFile, [
      `### Traces: ${report.a} and ${report.b}`,
      "",
      `${report.same} of ${report.compared} traces match${report.onlyIn.length ? `; ${report.onlyIn.length} recorded by one engine only` : ""}.`,
      ...(rows.length ? ["", `| Trace | First difference | ${report.a} | ${report.b} |`, "| --- | --- | --- | --- |", ...rows] : []),
      "",
      "To step through one: download the traces artifact, open it in the trace player (`haxcms-trace-player`, Open trace file), pick the trace from one engine, and Compare it with the same trace from the other.",
      "",
    ].join("\n"));
  }
  process.exit(bad ? 1 : 0);
}
