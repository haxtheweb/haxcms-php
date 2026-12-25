#!/usr/bin/env node
// The plugin spec as each HAX backend carries it (haxtheweb/issues#3450).
//
// The spec, its schemas, the reference engine, the conformance suite and the
// shipped core plugins are not installed from npm or Composer: every backend
// carries a copy (haxcms-nodejs src/lib/plugins/spec, haxcms-php
// system/backend/php/lib/plugins/spec), made by the ubiquity release from this
// repository, the same way the OpenAPI specs and compiled assets are copied.
//
//   node scripts/contract-copy.mjs <target folder>                 make the copy
//   node scripts/contract-copy.mjs --pre-release <target folder>   make it from a commit main does not have yet
//   node scripts/contract-copy.mjs --check <folder>                check a copy
//
// The copy is exactly the files this package publishes (package.json "files",
// plus package.json, README.md and LICENSE.md), as git has them committed, and
// CONTRACT.json: the source repository and commit, the spec version and a
// SHA-256 for every file.
//
// Invariants:
// - a copy is made only from a clean checkout, so the commit it names is
//   what was copied;
// - a copy is made only from a commit that main already has (origin/main), so
//   both backends carry published spec, never a feature branch's. Copying
//   anything else (seeding the CDN with what is next, testing ahead) takes
//   --pre-release or HAX_SPEC_COPY_PRE_RELEASE=1, and says so;
// - making a copy replaces the target folder whole: no file of an older copy
//   is left behind. So the target is a new or empty folder or an earlier copy
//   (it has a CONTRACT.json and is no git checkout); anything else is refused;
// - --check fails when any file is missing, changed or not in CONTRACT.json.
//   A backend's CI runs it on every change, so the copy is never edited by
//   hand: a change to the spec lands here first and arrives in the next copy.
//
// Node only, no dependencies: it runs from inside a copy too.
import { createHash } from "node:crypto";
import { execFileSync } from "node:child_process";
import { mkdirSync, readFileSync, readdirSync, rmSync, statSync, writeFileSync, existsSync, lstatSync } from "node:fs";
import { dirname, join, relative, resolve, sep } from "node:path";
import { fileURLToPath } from "node:url";

const MANIFEST = "CONTRACT.json";
const SOURCE = "https://github.com/haxtheweb/haxcms-plugins";
const ALWAYS = ["package.json", "README.md", "LICENSE.md"];

const sha256 = (file) => createHash("sha256").update(readFileSync(file)).digest("hex");
const posix = (p) => p.split(sep).join("/");

function git(cwd, args) {
  return execFileSync("git", args, { cwd, encoding: "utf8" });
}

/** The files a copy holds, relative to the repository root, sorted. */
export function contractFiles(root) {
  const pkg = JSON.parse(readFileSync(join(root, "package.json"), "utf8"));
  const entries = [...new Set([...(pkg.files || []), ...ALWAYS])];
  // committed files only: nothing ignored, nothing a local run left behind
  const tracked = git(root, ["ls-files", "-z"]).split("\0").filter(Boolean);
  const out = new Set();
  for (const entry of entries) {
    const clean = entry.replace(/^\.\//, "");
    const isFolder = clean.endsWith("/");
    for (const file of tracked) {
      if (isFolder ? file.startsWith(clean) : file === clean) {
        out.add(file);
      }
    }
  }
  return [...out].sort();
}

/**
 * Whether main has this commit: "yes", "no", or "unknown" when this checkout has no origin/main to ask
 * (a CI checkout of one commit). A shallow clone may not hold enough history to answer "yes"; fetch main.
 */
export function onMain(root, commit) {
  try {
    git(root, ["rev-parse", "--verify", "--quiet", "refs/remotes/origin/main"]);
  } catch {
    return "unknown";
  }
  try {
    git(root, ["merge-base", "--is-ancestor", commit, "refs/remotes/origin/main"]);
    return "yes";
  } catch {
    return "no";
  }
}

function copy(target, { preRelease = false } = {}) {
  const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
  if (git(root, ["status", "--porcelain"]).trim() !== "") {
    throw new Error(`${root} has uncommitted changes: commit or stash them, so the copy is what the commit says`);
  }
  const commit = git(root, ["rev-parse", "HEAD"]).trim();
  const published = onMain(root, commit);
  if (published === "no" && !preRelease) {
    throw new Error(
      `${commit.slice(0, 12)} is not on main (origin/main): the backends carry published spec only. ` +
        "Check out main and pull, or run git fetch origin main if it is already merged. " +
        "To copy it anyway on purpose (a pre-release), pass --pre-release or set HAX_SPEC_COPY_PRE_RELEASE=1.",
    );
  }
  if (published === "no") {
    console.warn(`contract-copy: PRE-RELEASE copy of ${commit.slice(0, 12)}, which main does not have yet`);
  } else if (published === "unknown") {
    console.warn("contract-copy: no origin/main in this checkout, so whether main has this commit was not checked");
  }
  const version = JSON.parse(readFileSync(join(root, "package.json"), "utf8")).version;
  const dest = resolve(target);
  if (dest === root || root.startsWith(dest + sep)) {
    throw new Error("the target folder cannot be this repository or hold it");
  }
  if (existsSync(dest)) {
    const held = readdirSync(dest);
    if (held.length && (!held.includes(MANIFEST) || held.includes(".git"))) {
      throw new Error(`${dest} is not a copy made by this script (no ${MANIFEST}, or a git checkout), and it would be replaced whole. Name the spec folder inside the backend, such as src/lib/plugins/spec`);
    }
  }
  rmSync(dest, { recursive: true, force: true });
  const files = {};
  for (const file of contractFiles(root)) {
    const from = join(root, file);
    if (!lstatSync(from).isFile()) {
      continue;
    }
    const to = join(dest, file);
    mkdirSync(dirname(to), { recursive: true });
    writeFileSync(to, readFileSync(from));
    files[file] = sha256(from);
  }
  const manifest = { source: SOURCE, commit, version, files };
  writeFileSync(join(dest, MANIFEST), JSON.stringify(manifest, null, 2) + "\n");
  return manifest;
}

function walk(dir, base = dir, out = []) {
  for (const name of readdirSync(dir)) {
    const full = join(dir, name);
    if (statSync(full).isDirectory()) {
      walk(full, base, out);
    } else {
      out.push(posix(relative(base, full)));
    }
  }
  return out;
}

/** What differs between a copy and its CONTRACT.json: { missing, changed, extra }. */
export function checkCopy(folder) {
  const dir = resolve(folder);
  const file = join(dir, MANIFEST);
  if (!existsSync(file)) {
    throw new Error(`${dir} has no ${MANIFEST}: it is not a copy made by scripts/contract-copy.mjs`);
  }
  const manifest = JSON.parse(readFileSync(file, "utf8"));
  const listed = manifest.files || {};
  const missing = [];
  const changed = [];
  for (const [path, hash] of Object.entries(listed)) {
    const full = join(dir, path);
    if (!full.startsWith(dir + sep)) {
      changed.push(path);
    } else if (!existsSync(full)) {
      missing.push(path);
    } else if (sha256(full) !== hash) {
      changed.push(path);
    }
  }
  const extra = walk(dir).filter((path) => path !== MANIFEST && !(path in listed));
  return { manifest, missing, changed, extra };
}

function main(argv) {
  if (argv[0] === "--check" && argv[1]) {
    const { manifest, missing, changed, extra } = checkCopy(argv[1]);
    const where = `${manifest.source}@${String(manifest.commit).slice(0, 12)} (spec ${manifest.version})`;
    if (!missing.length && !changed.length && !extra.length) {
      console.log(`ok   ${argv[1]} is ${where}: ${Object.keys(manifest.files).length} files`);
      return 0;
    }
    console.error(`FAIL ${argv[1]} is not ${where}:`);
    for (const p of missing) console.error(`       missing  ${p}`);
    for (const p of changed) console.error(`       changed  ${p}`);
    for (const p of extra) console.error(`       extra    ${p}`);
    console.error(
      "The copy is made by the ubiquity release (scripts/contract-copy.mjs in haxtheweb/haxcms-plugins); never edit it by hand. Change the spec there, then copy again.",
    );
    return 1;
  }
  const preRelease = argv.includes("--pre-release") || process.env.HAX_SPEC_COPY_PRE_RELEASE === "1";
  const rest = argv.filter((a) => a !== "--pre-release");
  if (rest.length === 1 && !rest[0].startsWith("-")) {
    const manifest = copy(rest[0], { preRelease });
    console.log(`copied ${Object.keys(manifest.files).length} files (spec ${manifest.version}, ${manifest.commit.slice(0, 12)}) to ${rest[0]}`);
    return 0;
  }
  console.error("usage: contract-copy.mjs [--pre-release] <target folder> | --check <folder>");
  return 2;
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  try {
    process.exit(main(process.argv.slice(2)));
  } catch (e) {
    console.error(`contract-copy: ${e.message}`);
    process.exit(1);
  }
}
