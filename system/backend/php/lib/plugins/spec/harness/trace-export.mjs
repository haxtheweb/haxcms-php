// Trace export for comparing engines (spec/06, Comparing engines in CI). With --traces <file>, a runner asks the
// backend to record every transaction (traceAll) and appends each case's traces to <file> as spec/06 export lines.
// A trace's id becomes <case>.<n>@<label>: the case, the transaction's place in it, and the engine that ran it, so
// two engines' files can be merged into one and still be told apart, and scripts/trace-diff.mjs pairs them by
// <case>.<n>. A backend adapter takes part by honouring traceAll and keeping exportedTraces, as the reference does,
// or by answering exportTraces() with the same lines.
import { appendFileSync, mkdirSync, writeFileSync } from "node:fs";
import { dirname, resolve } from "node:path";

export function traceFileArg(args) {
  const i = args.indexOf("--traces");
  if (i < 0) return null;
  const file = args[i + 1];
  if (!file || file.startsWith("--")) throw new Error("--traces needs a file to write");
  return resolve(file);
}

export function traceLabelArg(args, fallback) {
  const i = args.indexOf("--trace-label");
  const label = i >= 0 ? args[i + 1] : fallback;
  return String(label || "reference").replace(/[^A-Za-z0-9._-]/g, "-");
}

// start the file empty, so a rerun never mixes two runs
export function startTraceFile(file) {
  if (!file) return;
  mkdirSync(dirname(file), { recursive: true });
  writeFileSync(file, "");
}

export function recordTraces(backend) {
  backend.traceAll = true;
  backend.exportedTraces = [];
}

// the case's traces with their ids made stable and labelled; returns how many were written
export async function saveCaseTraces(file, backend, caseId, label) {
  if (!file) return 0;
  const lines = typeof backend.exportTraces === "function" ? await backend.exportTraces() : backend.exportedTraces || [];
  let n = 0;
  for (const line of lines) {
    n++;
    appendFileSync(file, JSON.stringify({ ...line, trace: `${caseId}.${n}@${label}` }) + "\n");
  }
  return n;
}
