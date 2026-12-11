#!/usr/bin/env node
// Records the trace of every transaction the conformance cases and every plugin's own cases run, as one spec/06
// NDJSON file per engine (spec/06, Comparing engines in CI). Compare two files with scripts/trace-diff.mjs, or open
// one in the trace player and Compare a trace with the same trace from the other engine.
// Usage: node scripts/export-traces.mjs --out <dir> [--runtime nodejs|php] [--backend <adapter module>] [--label <engine>]
//   reference engine, Node plugins:  node scripts/export-traces.mjs --out traces --runtime nodejs
//   reference engine, PHP plugins:   node scripts/export-traces.mjs --out traces --runtime php
//   a backend (spec/13 section 9):   node <spec>/scripts/export-traces.mjs --out traces --runtime php --backend test/plugins/haxcms-php-adapter.mjs --label haxcms-php
// Writes <dir>/<label>-<runtime>.ndjson (label defaults to reference, or backend with --backend). Exits 1 when a case
// failed, after writing what it recorded.
import { spawnSync } from "node:child_process";
import { existsSync, mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync, appendFileSync } from "node:fs";
import { join, dirname, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const args = process.argv.slice(2);
const opt = (name, fallback = null) => (args.includes(name) ? args[args.indexOf(name) + 1] : fallback);
const out = resolve(opt("--out", "traces"));
const runtime = opt("--runtime", "nodejs");
const backend = opt("--backend");
const label = String(opt("--label", backend ? "backend" : "reference")).replace(/[^A-Za-z0-9._-]/g, "-");
if (!["nodejs", "php"].includes(runtime)) throw new Error("--runtime is nodejs or php");

mkdirSync(out, { recursive: true });
const file = join(out, `${label}-${runtime}.ndjson`);
writeFileSync(file, "");
const parts = join(out, `.${label}-${runtime}`);
rmSync(parts, { recursive: true, force: true });
mkdirSync(parts, { recursive: true });
const pass = backend ? ["--backend", resolve(backend)] : [];
const failed = [];
const run = (name, script, extra) => {
  const part = join(parts, `${name.replace(/[^A-Za-z0-9._-]/g, "-")}.ndjson`);
  const r = spawnSync(process.execPath, [join(root, script), ...extra, "--runtime", runtime, ...pass, "--traces", part, "--trace-label", label], { stdio: ["ignore", "ignore", "inherit"] });
  if (r.status !== 0) failed.push(name);
  if (existsSync(part)) appendFileSync(file, readFileSync(part, "utf8"));
};

run("conformance", "conformance/run.mjs", []);
for (const tier of ["core-plugins", "optional-plugins", "conformance/reference"]) {
  if (!existsSync(join(root, tier))) continue;
  for (const name of readdirSync(join(root, tier)).sort()) {
    const dir = join(root, tier, name);
    if (existsSync(join(dir, "tests"))) run(`${tier}/${name}`, "harness/run-cases.mjs", [dir]);
  }
}
rmSync(parts, { recursive: true, force: true });
const lines = readFileSync(file, "utf8").split("\n").filter((l) => l.trim()).length;
console.log(`${failed.length ? "FAIL" : "ok  "} ${lines} trace(s) from ${label} (${runtime}) in ${file}${failed.length ? `; cases failed in: ${failed.join(", ")}` : ""}`);
process.exit(failed.length ? 1 : 0);
