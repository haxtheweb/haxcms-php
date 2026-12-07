// schema/core-contracts.json is generated from schema/core-contracts.yaml, the copy people edit. The reference engine
// imports the JSON so a bundler (haxcms-browser's Worker) can carry it without reading the package from disk.
//   node scripts/core-contracts-json.mjs          write the JSON
//   node scripts/core-contracts-json.mjs --check  fail if the JSON is out of date
import { readFileSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { parse } from "yaml";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(root, "schema/core-contracts.json");
const want = JSON.stringify(parse(readFileSync(join(root, "schema/core-contracts.yaml"), "utf8")), null, 2) + "\n";
if (process.argv.includes("--check")) {
  let have = "";
  try { have = readFileSync(out, "utf8"); } catch { /* missing counts as out of date */ }
  if (have !== want) {
    console.error("schema/core-contracts.json is out of date: run node scripts/core-contracts-json.mjs");
    process.exit(1);
  }
  console.log("core contracts json: up to date");
} else {
  writeFileSync(out, want);
  console.log("wrote schema/core-contracts.json");
}
