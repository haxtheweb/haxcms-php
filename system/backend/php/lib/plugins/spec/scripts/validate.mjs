#!/usr/bin/env node
// hax-plugin-validate: validate HAXcms plugin manifests and their registries.
// Usage: hax-plugin-validate [--json] [--strict] <plugin.yaml | plugin folder> [...]
// JSON output matches the other HAX validators: [{ file, errors: [{path,message}], warnings: [...] }], plus notes
// (facts that are not defects; --strict fails on warnings, never on notes) and derivedTags
import { findOperation, webmcpProblems } from "../harness/webmcp-tools.mjs";
import { ajv, compileOwn, validateManifest } from "./manifest-schema.mjs";
import { parse, parseDocument, parseAllDocuments, isMap, isPair, isScalar, visit } from "yaml";
import { createRequire } from "node:module";
import { existsSync, readFileSync, readdirSync, statSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { dirname, join, basename, resolve } from "node:path";
import { missingDocblocks } from "./plugin-docs.mjs";
import { backendNeeds, targetSummary, TARGET_NAMES } from "./backend-needs.mjs";
import { pluginText } from "./plugin-text.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, "..");
const args = process.argv.slice(2);
const asJson = args.includes("--json");
const strict = args.includes("--strict");
const targets = args.filter((a) => !a.startsWith("--"));
if (!targets.length) {
  console.error("usage: hax-plugin-validate [--json] [--strict] <plugin.yaml | plugin folder> [...]");
  process.exit(2);
}

const readJson = (p) => JSON.parse(readFileSync(p, "utf8"));
const readAny = (p) => (p.endsWith(".json") ? readJson(p) : parse(readFileSync(p, "utf8")));
const own = compileOwn;
const validators = {
  manifest: validateManifest,
  theme: own("theme-registry-entry.schema.json"),
  element: own("element-registry-entry.schema.json"),
  merlin: own("merlin-declaration.schema.json"),
  webmcp: own("webmcp-tool.schema.json"),
  datastores: own("datastores.schema.json"),
  entities: own("entities.schema.json"),
  locale: own("locale-overlay.schema.json"),
  prompts: own("prompts.schema.json"),
  testCases: own("test-case.schema.json"),
  hookDefs: own("hook-contracts.schema.json"),
  dashboard: own("dashboard-contribution.schema.json"),
  admin: own("admin.schema.json"),
  cli: own("cli-command.schema.json"),
  choices: own("skeleton-choices.schema.json"),
};
// the hook list is the names in hook-contracts.json; there is no second list to keep in step
const hookContracts = Object.fromEntries(readJson(join(root, "schema/hook-contracts.json")).map((c) => [c.name, c]));
const knownHooks = new Set(Object.keys(hookContracts));
// sub-paths of /plugins/<id>/ that core answers itself (spec/05): a plugin operation cannot take them
const RESERVED_PATHS = ["assets", "unpacked", "page", "openapi.json", "openapi.yaml", "enable", "disable", "settings"];
const knownCaps = new Set(readJson(join(root, "schema/capabilities.json")));
const cliReserved = new Set(readJson(join(root, "schema/cli-reserved.json")));
const knownCategories = new Set(readJson(join(root, "schema/categories.json")));
const derivedTagNames = Object.keys(readJson(join(root, "schema/derived-tags.json")));

// Derived tags: computed from the manifest so authors cannot hide security or longevity implications.
// the cron fields every backend reads (haxcms-nodejs cron.js, haxcms-php HAXCMSCron.php)
const CRON_NAMES = [[], [], [], "jan feb mar apr may jun jul aug sep oct nov dec".split(" "), "sun mon tue wed thu fri sat".split(" ")];
const CRON_ENDS = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]];
function isCron(expression) {
  const fields = expression.trim().split(/\s+/);
  return fields.length === 5 && fields.every((field, i) => field.split(",").every((part) => {
    const m = /^(?:\*|([a-z]{3}|\d{1,2})(?:-([a-z]{3}|\d{1,2}))?)(?:\/[1-9]\d?)?$/i.exec(part);
    if (!m) return false;
    const [min, max] = CRON_ENDS[i];
    const value = (t) => (/^\d/.test(t) ? Number(t) : CRON_NAMES[i].includes(t.toLowerCase()) ? CRON_NAMES[i].indexOf(t.toLowerCase()) + min : -1);
    const from = m[1] ? value(m[1]) : min, to = m[2] ? value(m[2]) : from;
    return from >= min && to <= max && from <= to;
  }));
}
function derivedTags(m, dir) {
  let api = null;
  try { if (dir && m.openapi && existsSync(join(dir, m.openapi))) api = readAny(join(dir, m.openapi)); } catch { api = null; }
  const needs = backendNeeds(m, api);
  const fits = targetSummary(m, needs);
  const caps = m.capabilities || [];
  const has = (c) => caps.some((x) => x === c || x.startsWith(c + ":"));
  const t = [];
  if (m.staticCapable === false || m.openapi) t.push("needs-server");
  if (needs.includes("visitors")) t.push("needs-reachable-server");
  if (fits.browser === "no") t.push("not-in-browser");
  if (fits.desktop === "no") t.push("not-on-desktop");
  if (has("exec")) t.push("runs-commands");
  if (has("network")) t.push("sends-data-out");
  if (has("mail:send")) t.push("sends-mail");
  if (has("settings:secret")) t.push("stores-secrets");
  if (has("output:inject")) t.push("injects-output");
  if (has("output:managedFiles")) t.push("writes-files");
  if (has("users") || has("userData")) t.push("reads-user-data");
  if (m.kind !== "pack" && (m.runtimes || []).length === 1) t.push("single-runtime");
  if (m.privacy && m.privacy.tracking === true) t.push("tracks-users");
  if (["experimental", "deprecated", "obsolete"].includes(m.lifecycle)) t.push("not-stable");
  if (m.untested === true) t.push("untested");
  if (has("users:full")) t.push("full-user-records");
  if (has("visitors:identity")) t.push("knows-visitors");
  if (has("sites:read")) t.push("reads-all-sites");
  if ((m.egress || []).some((e) => e && e.any === true)) t.push("reaches-any-host");
  if ((m.egress || []).some((e) => e && e.input)) t.push("reaches-given-url");
  if ([...(m.egress || []), ...((m.privacy && m.privacy.recipients) || [])].some((e) => e && e.setting)) t.push("admin-chosen-hosts");
  return t;
}
// YAML both backends read the same way (spec/02, YAML profile). The two parsers differ at the edges: the Node one
// accepts `{ description: Sent from another site, or refused }` as two keys (the second with no value) where the PHP
// one refuses the file, so a plugin that validated here did not load in haxcms-php. These are rejected for everyone.
function yamlProblems(text) {
  const out = [];
  let doc;
  try { doc = parseDocument(text, { uniqueKeys: true, prettyErrors: true }); } catch (e) { return [String(e.message)]; }
  for (const e of doc.errors) out.push(`line ${e.linePos ? e.linePos[0].line : "?"}: ${e.message.split("\n")[0]}`);
  const lineOf = (node) => { const o = node && node.range ? node.range[0] : null; return o === null ? "?" : text.slice(0, o).split("\n").length; };
  if (parseAllDocuments(text).length > 1) out.push("more than one document in the file (---): use one");
  visit(doc, {
    Map(_, map) {
      if (!map.flow) return;
      for (const pair of map.items) {
        if (isPair(pair) && (pair.value === null || (isScalar(pair.value) && pair.value.value === null && pair.value.source === undefined && pair.value.range && pair.value.range[0] === pair.value.range[1]))) {
          out.push(`line ${lineOf(pair.key)}: "${isScalar(pair.key) ? pair.key.value : "?"}" has no value inside { }. A comma in an unquoted value ends it: put the value in quotes`);
        }
      }
    },
    Seq(_, seq) {
      if (!seq.flow) return;
      for (const item of seq.items) if (isMap(item) && !item.flow && item.items.length === 1 && isPair(item.items[0]) && item.items[0].value === null) out.push(`line ${lineOf(item)}: a key with no value inside [ ]: put the text in quotes`);
    },
  });
  return out;
}
function frontmatter(text) {
  const mt = /^---\n([\s\S]*?)\n---/.exec(text);
  if (!mt) return null;
  try { return parse(mt[1]); } catch { return null; }
}

// Optional external schemas (resolved from this package, then the cwd)
const requireFrom = [join(here, "noop.js"), join(process.cwd(), "noop.js")];
function external(pkgFile) {
  for (const from of requireFrom) {
    try {
      return readJson(createRequire(from).resolve(pkgFile));
    } catch { /* try next */ }
  }
  return null;
}
const ext = {};
function extValidator(key, pkgFile, subpath, siblings = []) {
  if (key in ext) return ext[key];
  for (const sib of siblings) {
    const ss = external(sib);
    if (ss && !ajv.getSchema(ss.$id)) ajv.addSchema(ss);
  }
  const sc = external(pkgFile);
  if (!sc) return (ext[key] = null);
  if (!ajv.getSchema(sc.$id)) ajv.addSchema(sc);
  return (ext[key] = ajv.compile(subpath ? { $ref: `${sc.$id}${subpath}` } : { $ref: sc.$id }));
}
const optionSchema = () => {
  const sc = external("@haxtheweb/merlin-schema/merlin-option.schema.json");
  if (!sc) return null;
  if (!ajv.getSchema(sc.$id)) ajv.addSchema(sc);
  return ajv.getSchema(sc.$id);
};

function fmt(errors) {
  return (errors || []).map((e) => ({ path: e.instancePath || "/", message: `${e.message}${e.params && e.params.additionalProperty ? ` ("${e.params.additionalProperty}")` : ""}` }));
}
function resolvePkg(spec) {
  for (const from of requireFrom) { try { return createRequire(from).resolve(spec); } catch { /* next */ } }
  return null;
}
function listFiles(dir, exts) {
  if (!existsSync(dir)) return [];
  return readdirSync(dir).filter((n) => exts.some((x) => n.endsWith(x))).sort().map((n) => join(dir, n));
}

function validatePlugin(manifestPath) {
  const dir = dirname(manifestPath);
  const errors = [];
  const warnings = [];
  const err = (path, message) => errors.push({ path, message });
  const warn = (path, message) => warnings.push({ path, message });
  // notes: facts about a plugin that are not defects, so --strict never fails on them. A fact a derived tag already
  // discloses to admins and deployments (single-runtime, reaches-any-host, admin-chosen-hosts) is a note, and so is
  // what this validator could not check where it runs (a package that is not installed here).
  const notes = [];
  const note = (path, message) => notes.push({ path, message });
  const rel = (f) => f.slice(dir.length + 1);
  const rel2 = rel;
  let m;
  try { m = readAny(manifestPath); } catch (e) { err("/", `cannot parse: ${e.message}`); return { file: manifestPath, errors, warnings, notes }; }
  // every YAML file the plugin ships must read the same in both backends
  {
    const skip = new Set(["node_modules", ".git", "vendor"]);
    const all = (d) => readdirSync(d).flatMap((n) => (skip.has(n) ? [] : statSync(join(d, n)).isDirectory() ? all(join(d, n)) : [join(d, n)]));
    for (const f of all(dir).filter((x) => /\.ya?ml$/.test(x))) for (const problem of yamlProblems(readFileSync(f, "utf8"))) err(rel(f), `YAML both backends must read alike: ${problem}`);
  }
  if (!validators.manifest(m)) fmt(validators.manifest.errors).forEach((e) => err(e.path, e.message));
  if (!m || typeof m !== "object") return { file: manifestPath, errors, warnings, notes };
  if (m.id && basename(dir) !== m.id) err("/id", `id "${m.id}" must equal the plugin folder name "${basename(dir)}"`);
  for (const key of ["openapi", "entities", "contracts", "datastores", "settings", "admin", "hookDefinitions"]) {
    if (m[key] && !existsSync(join(dir, m[key]))) err(`/${key}`, `file not found: ${m[key]}`);
  }
  for (const rt of m.runtimes || []) {
    const entry = m.entry && m.entry[rt];
    if (!entry) err("/entry", `runtime ${rt} declared but no entry.${rt}`);
    else if (!existsSync(join(dir, entry))) err(`/entry/${rt}`, `file not found: ${entry}`);
  }
  for (const rt of Object.keys(m.entry || {})) if (!(m.runtimes || []).includes(rt)) err("/entry", `entry.${rt} but runtime ${rt} is not in runtimes`);
  // core plugins ship with both backends, so they must run on both; a community plugin may pick one (derived tag single-runtime)
  if (m.runtimes && m.runtimes.length < 2 && m.kind !== "pack") {
    const other = ["nodejs", "php"].filter((r) => !m.runtimes.includes(r)).join(" and ");
    if (m.core) err("/runtimes", `core plugins must provide both nodejs and php (missing ${other})`);
    else note("/runtimes", `single runtime: ${other} backends refuse this plugin (no ${other} implementation)`);
  }
  if (m.unpacksPackages && !(m.capabilities || []).includes("files:write")) err("/unpacksPackages", "a plugin that unpacks packages into the site needs files:write");
  if (m.unpacksPackages && Array.isArray(m.enableScopes) && !m.enableScopes.includes("site")) err("/unpacksPackages", "packages are unpacked into a site, and enableScopes does not include site");
  if (m.targets && m.kind === "pack") warn("/targets", "a pack has no backend code, so it runs on every target; targets has no effect");
  for (const t of m.targets || []) if ((m.runtimes || []).length && !["nodejs"].some((r) => m.runtimes.includes(r)) && t !== "server") err("/targets", `${t} runs haxcms-nodejs: a plugin without a nodejs runtime cannot list it`);
  if (m.openapi && existsSync(join(dir, m.openapi))) {
    const api = readAny(join(dir, m.openapi));
    for (const [path, ops] of Object.entries(api.paths || {})) for (const [verb, op] of Object.entries(ops || {})) {
      const rl = op && typeof op === "object" ? op["x-hax-rate-limit"] : undefined;
      if (rl !== undefined && !(rl && Number.isInteger(rl.requests) && rl.requests > 0 && ["second", "minute", "hour"].includes(rl.per))) err(`${m.openapi}/paths/${path}/${verb}`, "x-hax-rate-limit must be { requests: <whole number above 0>, per: second | minute | hour }");
      // x-hax-reauth (spec/05, A fresh sign-in check): one of the actions the manifest's reauthentication lists, never
      // `enable` (that one guards turning the plugin on), and only on an operation that always asks who is calling
      const ra = op && typeof op === "object" ? op["x-hax-reauth"] : undefined;
      if (ra !== undefined) {
        const where = `${m.openapi}/paths/${path}/${verb}`;
        const actions = m.reauthentication && typeof m.reauthentication === "object" ? Object.keys(m.reauthentication) : [];
        const sec = op.security || api.security || [];
        if (typeof ra !== "string" || !actions.includes(ra)) err(where, `x-hax-reauth must name an action of the manifest's reauthentication (${actions.filter((a) => a !== "enable").join(", ") || "none declared"})`);
        else if (ra === "enable") err(where, "x-hax-reauth: enable is reserved for turning the plugin on; give the operation an action of its own");
        if (op["x-hax-public"] === true || !Array.isArray(sec) || sec.some((r) => !r || !("bearerAuth" in r))) err(where, "x-hax-reauth needs an operation that always asks for bearerAuth: not x-hax-public, and no empty {} requirement");
        if (op["x-hax-proxy"] !== undefined) err(where, "x-hax-reauth cannot be combined with x-hax-proxy");
      }
      // x-hax-visitor (spec/05, Who is visiting): for a site operation visitors can reach, of a plugin that declares
      // the capability its admin is shown
      const vi = op && typeof op === "object" ? op["x-hax-visitor"] : undefined;
      if (vi !== undefined) {
        const where = `${m.openapi}/paths/${path}/${verb}`;
        const sec = op.security || api.security || [];
        if (!["required", "optional"].includes(vi)) err(where, "x-hax-visitor must be required or optional");
        if (!(m.capabilities || []).includes("visitors:identity")) err(where, "x-hax-visitor needs the visitors:identity capability");
        if (op["x-hax-public"] !== true && !(Array.isArray(sec) && sec.some((r) => r && !Object.keys(r).length))) err(where, "x-hax-visitor is for an operation visitors can reach: x-hax-public, or an empty {} requirement next to a real one");
        if ((op["x-hax-scope"] || api["x-hax-scope"] || "site") !== "site") err(where, "x-hax-visitor works on site operations only: a visitor visits a site");
        if (op["x-hax-proxy"] !== undefined) err(where, "x-hax-visitor cannot be combined with x-hax-proxy");
      }
    }
    // every action the manifest declares is used: `enable` by turning the plugin on, any other by an operation
    if (m.reauthentication && typeof m.reauthentication === "object") {
      const named = new Set();
      for (const ops of Object.values(api.paths || {})) for (const op of Object.values(ops || {})) if (op && typeof op === "object" && typeof op["x-hax-reauth"] === "string") named.add(op["x-hax-reauth"]);
      for (const action of Object.keys(m.reauthentication)) if (action !== "enable" && !named.has(action)) err("plugin.yaml/reauthentication", `no operation names the action "${action}" with x-hax-reauth`);
    }
    for (const path of Object.keys(api.paths || {})) { const first = String(path).split("/").filter(Boolean)[0]; if (RESERVED_PATHS.includes(first)) err(`${m.openapi}/paths/${path}`, `"${first}" is a reserved sub-path of /plugins/<id>/ that core answers itself; choose another path`); }
    const scopes = [api["x-hax-scope"], ...Object.values(api.paths || {}).flatMap((p) => Object.values(p).map((op) => op && op["x-hax-scope"]))].filter((x) => x !== undefined);
    for (const sc of scopes) if (!["site", "system"].includes(sc)) err(`${m.openapi}`, `x-hax-scope must be site or system (got "${sc}")`);
    // x-hax-transaction: atomic runs the whole operation in one atomic transaction (spec/06, Transactions)
    const txModes = [api["x-hax-transaction"], ...Object.values(api.paths || {}).flatMap((p) => Object.values(p).map((op) => op && op["x-hax-transaction"]))].filter((x) => x !== undefined);
    for (const t of txModes) if (t !== "atomic") err(`${m.openapi}`, `x-hax-transaction must be atomic (got "${t}"); leave it out for the default`);
    for (const [path, ops] of Object.entries(api.paths || {})) for (const [verb, op] of Object.entries(ops)) if (op && typeof op === "object" && op.operationId && op["x-hax-public"] !== true && !op.security && !api.security) err(`${m.openapi}/paths/${path}/${verb}`, `operation "${op.operationId}" declares no security; add security or x-hax-public: true (fail-closed)`);
    for (const [path, ops] of Object.entries(api.paths || {})) for (const [verb, op] of Object.entries(ops)) { const sec = op && typeof op === "object" && (op.security || api.security); if (op && op.operationId && Array.isArray(sec) && sec.length && sec.every((r) => !r || !Object.keys(r).length)) err(`${m.openapi}/paths/${path}/${verb}`, `operation "${op.operationId}" lists only the optional requirement {}; pair it with a real one (bearerAuth) or mark it x-hax-public: true`); }
    // x-hax-well-known: core also serves this operation at /.well-known/<name>. Only names core reserves (the root of the
    // origin is core's), only public GETs at system scope; the loader refuses a second plugin claiming the same name
    const WELL_KNOWN = ["oauth-authorization-server", "oauth-protected-resource", "openid-configuration"];
    for (const [path, ops] of Object.entries(api.paths || {})) for (const [verb, op] of Object.entries(ops)) {
      if (!op || typeof op !== "object" || op["x-hax-well-known"] === undefined) continue;
      const where = `${m.openapi}/paths/${path}/${verb}`;
      const wk = op["x-hax-well-known"];
      if (!WELL_KNOWN.includes(wk)) err(where, `x-hax-well-known must be one of ${WELL_KNOWN.join(", ")} (got "${wk}")`);
      if (verb !== "get" || op["x-hax-public"] !== true) err(where, "x-hax-well-known is for public GET operations (x-hax-public: true)");
      if ((op["x-hax-scope"] || api["x-hax-scope"] || "site") !== "system") err(where, "x-hax-well-known operations must be x-hax-scope: system");
    }
    // x-hax-proxy: core answers the operation from the declaration (GET only, egress-listed host, settings templates)
    const fields = m.settings && existsSync(join(dir, m.settings)) ? new Set((readJson(join(dir, m.settings)).configure || []).map((f) => f.property)) : new Set();
    for (const [path, ops] of Object.entries(api.paths || {})) for (const [verb, op] of Object.entries(ops)) {
      if (!op || !op.operationId) continue;
      const px = op["x-hax-proxy"];
      const where = `${m.openapi}/paths/${path}/${verb}`;
      if (!px) { if (!m.entry) err(where, `"${op.operationId}" has no code to run: the plugin has no entry, so every operation must be an x-hax-proxy`); continue; }
      if (verb !== "get") err(where, "x-hax-proxy is for GET operations only");
      let host = null; try { host = new URL(String(px.url).replace(/\{\{[^}]+\}\}/g, "x")).hostname; } catch { err(where, "x-hax-proxy url is not a URL"); }
      if (host && (!(m.capabilities || []).includes("network:egress") || !(m.egress || []).includes(host))) err(where, `x-hax-proxy host ${host} must be listed in egress (with network:egress)`);
      for (const v of [px.url, ...Object.values(px.query || {})]) for (const t of String(v).matchAll(/\{\{([^}]+)\}\}/g)) {
        const mm = /^settings\.(\w+)$/.exec(t[1].trim());
        if (!mm) err(where, `x-hax-proxy template {{${t[1]}}} may only read settings.<field>`);
        else if (!fields.has(mm[1])) err(where, `x-hax-proxy reads settings.${mm[1]}, which is not a field in the settings form`);
      }
      if (px.pass && (!Array.isArray(px.pass) || px.pass.some((k) => typeof k !== "string"))) err(where, "x-hax-proxy pass is a list of query parameter names");
    }
    for (const [path, ops] of Object.entries(api.paths || {})) for (const [verb, op] of Object.entries(ops)) if (op && op.operationId && m.id && !op.operationId.startsWith(m.id.replace(/-([a-z0-9])/g, (_, c) => c.toUpperCase()))) err(`${m.openapi}/paths/${path}/${verb}`, `operationId "${op.operationId}" must start with the plugin id "${m.id}"`);
  }
  if (m.legacy && m.legacy.routes) for (const [path, op] of Object.entries(m.legacy.routes)) {
    if (!/^((GET|POST|PUT|PATCH|DELETE) )?\/(x|system)\/api\//.test(path)) err(`/legacy/routes/${path}`, "old route must be a core path (/x/api/... or /system/api/...), optionally after a method");
    if (m.openapi && existsSync(join(dir, m.openapi))) { const api = readAny(join(dir, m.openapi)); const ids = Object.values(api.paths || {}).flatMap((v) => Object.values(v).map((o) => o && o.operationId)); if (!ids.includes(op)) err(`/legacy/routes/${path}`, `"${op}" is not an operation in ${m.openapi}`); }
  }
  if (m.openapi && m.staticCapable !== false && !m.staticFallback) warn("/staticCapable", "plugin has routes: set staticCapable: false so it is tagged as needing a server, or say what static copies get in staticFallback");
  // plugin-defined hooks and aliases
  const ownHooks = {};
  if (m.hookDefinitions && existsSync(join(dir, m.hookDefinitions))) {
    const defs = readAny(join(dir, m.hookDefinitions));
    if (!validators.hookDefs(defs)) fmt(validators.hookDefs.errors).forEach((e) => err(`${m.hookDefinitions}${e.path === "/" ? "" : e.path}`, e.message));
    else for (const [i, d] of defs.entries()) {
      if (m.id && !d.name.startsWith(m.id + ".")) err(`${m.hookDefinitions}/${i}/name`, `plugin-defined hook "${d.name}" must start with "${m.id}."`);
      if (knownHooks.has(d.name)) err(`${m.hookDefinitions}/${i}/name`, `"${d.name}" is already a core hook`);
      ownHooks[d.name] = d;
    }
    for (const [i, d] of Object.entries(Object.values(ownHooks))) for (const a of d.aliasOf || []) if (!knownHooks.has(a.hook) && !ownHooks[a.hook]) err(`${m.hookDefinitions}/${i}/aliasOf`, `alias target "${a.hook}" is not a core hook or one this plugin defines`);
  }
  for (const [i, h] of (m.hooks || []).entries()) if (h.stage !== undefined) { const st = (hookContracts[h.name] || {}).stages; if (!st) err(`/hooks/${i}/stage`, `${h.name} has no stages`); else if (!st.includes(h.stage)) err(`/hooks/${i}/stage`, `${h.name} stages are ${st.join(", ")}`); }
  for (const [i, h] of (m.hooks || []).entries()) if (h.trace && h.name !== "transaction.after.end") err(`/hooks/${i}/trace`, `${h.name} cannot carry trace; only transaction.after.end does (spec/06, Traces)`);
  for (const [i, h] of (m.hooks || []).entries()) {
    if (!h.traceSetting) continue;
    if (h.trace !== true) { err(`/hooks/${i}/traceSetting`, "traceSetting needs trace: true on the same subscription"); continue; }
    const f = m.settings && existsSync(join(dir, m.settings)) ? (readJson(join(dir, m.settings)).configure || []).find((x) => x.property === h.traceSetting) : null;
    if (!f) err(`/hooks/${i}/traceSetting`, `"${h.traceSetting}" is not a field in the settings form`);
    else if (f.inputMethod !== "boolean") err(`/hooks/${i}/traceSetting`, `"${h.traceSetting}" must be a boolean field`);
  }
  for (const [i, h] of (m.hooks || []).entries()) if (h.detached && hookContracts[h.name] && !hookContracts[h.name].detachable) err(`/hooks/${i}/detached`, `${h.name} cannot be detached (${hookContracts[h.name].phase === "before" ? "before hooks run in the save path" : "the caller waits for its result"})`);
  const related = new Set([...(m.dependencies || []), ...(m.suggests || [])].map((d) => d.split("@")[0]));
  for (const [i, h] of (m.hooks || []).entries()) {
    if (knownHooks.has(h.name) || ownHooks[h.name]) continue;
    const owner = h.name.split(".")[0];
    if (related.has(owner)) continue; // another plugin's hook: hard (dependencies) or soft (suggests, inactive when absent)
    warn(`/hooks/${i}/name`, `"${h.name}" is not a core hook; if plugin "${owner}" defines it, list it in dependencies or suggests`);
  }
  for (const [i, c] of (m.capabilities || []).entries()) if (!knownCaps.has(c)) warn(`/capabilities/${i}`, `unknown capability "${c}" (open vocabulary; the loader will warn)`);
  if (m.dependencies && m.id && m.dependencies.some((d) => d.split("@")[0] === m.id)) err("/dependencies", "a plugin cannot depend on itself");
  const prefix = m.tagPrefix;
  const checkTag = (where, tag) => {
    if (prefix && !tag.startsWith(prefix)) err(where, `tag "${tag}" must start with tagPrefix "${prefix}"`);
    if (!prefix) warn(where, `tag "${tag}" declared without a tagPrefix in plugin.yaml`);
  };
  // static scan: child processes must be declared (exec:run capability and the exec list)
  // JS: any use of child_process; PHP: the process functions (a method call such as regex.exec() is not one)
  const execPatternJs = /\bchild_process\b|\b(execSync|execFileSync|spawnSync)\s*\(|\bctx\.exec\s*\(/;
  const execPatternPhp = /(?<![>\w:$])(shell_exec|proc_open|passthru|popen|exec|system|pcntl_exec)\s*\(|`[^`]*\$|\$ctx->exec\s*\(/;
  for (const rt of ["nodejs", "php"]) {
    const srcDir = join(dir, "src", rt);
    const walk = (d) => (existsSync(d) ? readdirSync(d).flatMap((n) => (statSync(join(d, n)).isDirectory() ? walk(join(d, n)) : [join(d, n)])) : []);
    for (const f of walk(srcDir).filter((x) => /\.(m?js|cjs|php)$/.test(x))) {
      const code = readFileSync(f, "utf8").replace(/\/\/[^\n]*|\/\*[\s\S]*?\*\//g, "");
      // PHP: look for the backtick operator and process functions outside string literals (a regex such as '/`x`/' is not one)
      const scan = f.endsWith(".php") ? code.replace(/'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"/g, "''") : code;
      if ((f.endsWith(".php") ? execPatternPhp : execPatternJs).test(scan) && !(m.capabilities || []).includes("exec:run")) err(rel2(f), "spawns a process but the manifest lacks the exec:run capability (and an exec list)");
      // the runtime clock makes generated output differ between runs and backends; ctx.now() is frozen in tests
      if ((f.endsWith(".php") ? /(?<![>\w:$])(time|microtime)\s*\(|new\s+DateTime\(\s*['"]now['"]/ : /\bDate\.now\s*\(/).test(code)) warn(rel2(f), "reads the runtime clock; use ctx.now() so output is reproducible and testable");
      // the command named in the call must be in the exec list; a computed command name cannot be checked
      const callRe = f.endsWith(".php") ? /(?:\bproc_open\(\s*\[|\$ctx->exec\()\s*['"]([^'"]+)['"]/g : /\b(?:spawn|execFile|spawnSync|execFileSync|ctx\.exec)\(\s*(?:(["'`])([^"'`]+)\1|([A-Za-z_$][\w$.]*))/g;
      for (const mm of code.matchAll(callRe)) {
        const cmd = f.endsWith(".php") ? mm[1] : mm[2];
        if (cmd && !(m.exec || []).includes(cmd)) err(rel2(f), `runs "${cmd}", which is not in the exec list`);
        if (!cmd && !f.endsWith(".php")) warn(rel2(f), `runs a command named by ${mm[3]}; only literal names can be checked against the exec list`);
      }
    }
  }
  // registries
  for (const f of listFiles(join(dir, "registries/themes"), [".json", ".yaml", ".yml"])) {
    const t = readAny(f);
    if (!validators.theme(t)) fmt(validators.theme.errors).forEach((e) => err(`${rel(f)}${e.path === "/" ? "" : e.path}`, e.message));
    else checkTag(rel(f), t.element);
  }
  for (const f of listFiles(join(dir, "registries/elements"), [".json", ".yaml", ".yml"])) {
    const t = readAny(f);
    if (!validators.element(t)) { fmt(validators.element.errors).forEach((e) => err(`${rel(f)}${e.path === "/" ? "" : e.path}`, e.message)); continue; }
    checkTag(rel(f), t.tag);
    // a path is a file this plugin ships (frontend/dist/...) or a package specifier resolved through the import map
    const isSpecifier = (x) => /^@?[a-z0-9][\w.-]*\/[\w./-]+$/.test(x) && !x.startsWith("frontend/");
    if (!isSpecifier(t.path) && !existsSync(join(dir, t.path))) err(rel(f), `element file not found: ${t.path}`);
    if (isSpecifier(t.path) && !resolvePkg(t.path)) note(rel(f), `${t.path} is a package specifier that is not installed here; it resolves through the site's import map`);
    if (t.haxProperties && isSpecifier(t.haxProperties)) {
      const found = resolvePkg(t.haxProperties);
      const v = extValidator("haxProperties", "@haxtheweb/hax-schema/schema/haxProperties.schema.json");
      if (!found) note(rel(f), `${t.haxProperties} not installed here; not validated`);
      else if (v && !v(readJson(found))) fmt(v.errors).forEach((e) => err(`${t.haxProperties}${e.path === "/" ? "" : e.path}`, e.message));
    } else if (t.haxProperties) {
      const hp = join(dir, t.haxProperties);
      const v = extValidator("haxProperties", "@haxtheweb/hax-schema/schema/haxProperties.schema.json");
      if (!existsSync(hp)) err(rel(f), `haxProperties file not found: ${t.haxProperties}`);
      else if (!v) warn(rel(f), "@haxtheweb/hax-schema not installed; haxProperties not validated");
      else if (!v(readJson(hp))) fmt(v.errors).forEach((e) => err(`${t.haxProperties}${e.path === "/" ? "" : e.path}`, e.message));
    }
  }
  for (const f of listFiles(join(dir, "registries/skeletons"), [".json"])) {
    // a skeleton with choices is a Kit: createSite asks them before it builds the site (haxtheweb/issues#3434)
    const sk = readJson(f);
    if (sk && sk.choices !== undefined) {
      if (!validators.choices(sk.choices)) fmt(validators.choices.errors).forEach((e) => err(`${rel(f)}/choices${e.path === "/" ? "" : e.path}`, e.message));
      else {
        const pageIds = new Set(((sk.build || {}).items || []).map((item) => item && item.id).filter(Boolean).map(String));
        const seenIds = new Set();
        for (const [i, c] of sk.choices.entries()) {
          if (seenIds.has(c.id)) err(`${rel(f)}/choices/${i}/id`, `choice id "${c.id}" is used twice`);
          seenIds.add(c.id);
          const values = (c.options || []).map((o) => o.value);
          if (c.type === "pages") for (const [j, v] of values.entries()) if (!pageIds.has(v)) err(`${rel(f)}/choices/${i}/options/${j}`, `page "${v}" is not in this skeleton's build.items`);
          const defaults = c.default === undefined ? [] : Array.isArray(c.default) ? c.default : [c.default];
          if (values.length && c.type !== "boolean" && c.type !== "text" && defaults.some((d) => !values.includes(d))) err(`${rel(f)}/choices/${i}/default`, "default must be one of the choice's option values");
        }
      }
    }
    const v = extValidator("skeleton", "@haxtheweb/json-outline-schema-spec/schema/skeleton.schema.json", null, ["@haxtheweb/json-outline-schema-spec/schema/json-outline-schema.schema.json", "@haxtheweb/json-outline-schema-spec/schema/haxcms-site.schema.json"]);
    if (!v) { warn(rel(f), "@haxtheweb/json-outline-schema-spec not installed; skeleton not validated"); continue; }
    if (!v(readJson(f))) fmt(v.errors).forEach((e) => err(`${rel(f)}${e.path === "/" ? "" : e.path}`, e.message));
  }
  for (const f of listFiles(join(dir, "registries/merlin"), [".json", ".yaml", ".yml"])) {
    const d = readAny(f);
    if (!validators.merlin(d)) { fmt(validators.merlin.errors).forEach((e) => err(`${rel(f)}${e.path === "/" ? "" : e.path}`, e.message)); continue; }
    const ov = optionSchema();
    if (!ov) { warn(rel(f), "@haxtheweb/merlin-schema not installed; option not validated"); continue; }
    const option = structuredClone(d.option);
    if (option.eventName === "super-daemon-run-program") option.value.program = "host-supplied";
    if (!ov(option)) fmt(ov.errors).forEach((e) => err(`${rel(f)}/option${e.path === "/" ? "" : e.path}`, e.message));
  }
  for (const f of listFiles(join(dir, "registries/appstore"), [".json"])) {
    const v = extValidator("appstore", "@haxtheweb/appstore-spec/schema/appstore.schema.json");
    if (!v) { warn(rel(f), "@haxtheweb/appstore-spec not installed; appstore fragment not validated"); continue; }
    if (!v(readJson(f))) fmt(v.errors).forEach((e) => err(`${rel(f)}${e.path === "/" ? "" : e.path}`, e.message));
  }
  const checkFile = (key, v) => {
    if (!m[key] || !existsSync(join(dir, m[key]))) return;
    const doc = readAny(join(dir, m[key]));
    if (!v(doc)) fmt(v.errors).forEach((e) => err(`${m[key]}${e.path === "/" ? "" : e.path}`, e.message));
    return doc;
  };
  const stores = checkFile("datastores", validators.datastores);
  const ents = checkFile("entities", validators.entities);
  if (stores) for (const st of stores.stores || []) if (st.scope === "package" && !existsSync(join(dir, "data", st.file))) err(`${m.datastores}`, `package store "${st.id}" file not found: data/${st.file}`);
  if (stores && ents && ents.entities) {
    const ids = new Set(stores.stores.map((x) => x.id));
    for (const [name, e] of Object.entries(ents.entities)) if (e.store && !ids.has(e.store)) err(`${m.entities}/entities/${name}/store`, `unknown store "${e.store}" (not in ${m.datastores})`);
  }
  // entities other plugins may ship records of, and the records this one ships (spec/04, Shipped records). Whether
  // another plugin's entity takes them is known only once both are installed; the engine checks that at load.
  const ownEntities = (ents && ents.entities) || {};
  for (const [name, e] of Object.entries(ownEntities)) {
    if (!e.shippable) continue;
    if (!e.store) err(`${m.entities}/entities/${name}/shippable`, "a shippable entity needs a store of its own, where a site's copies are kept");
    if (e.primaryKey && e.primaryKey !== "uuid") err(`${m.entities}/entities/${name}/shippable`, "a shippable entity is keyed by uuid");
    if (e.fields && e.fields.shipped) err(`${m.entities}/entities/${name}/fields/shipped`, "core sets `shipped` on a shipped record; name the field something else");
  }
  // what a view can use of an entity (spec/04): each field comes from one the entity has
  for (const [name, e] of Object.entries(ownEntities)) {
    for (const [field, f] of Object.entries((e.views && e.views.fields) || {})) {
      const from = (f && f.from) || field;
      if (!(e.fields || {})[from]) err(`${m.entities}/entities/${name}/views/fields/${field}`, `"${from}" is not one of the entity's fields; name the one it comes from with from`);
    }
  }
  const recordsDir = join(dir, "registries/records");
  if (existsSync(recordsDir)) {
    const shippedIds = new Set();
    for (const type of readdirSync(recordsDir).sort()) {
      if (!statSync(join(recordsDir, type)).isDirectory()) { err(`registries/records/${type}`, "records go in a folder named after their entity"); continue; }
      const own = ownEntities[type];
      if (own && !own.shippable) err(`registries/records/${type}`, `entity "${type}" is not shippable (${m.entities})`);
      if (!own && !(m.dependencies || []).length && !(m.suggests || []).length) err(`registries/records/${type}`, `list the plugin that defines "${type}" in dependencies, or in suggests when this plugin works without it`);
      for (const f of listFiles(join(recordsDir, type), [".yaml", ".yml", ".json"])) {
        const r = readAny(f);
        if (!r || typeof r !== "object" || Array.isArray(r)) { err(rel(f), "a record file holds one record"); continue; }
        if (!/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(String(r.uuid))) err(`${rel(f)}/uuid`, "a shipped record needs a fixed uuid; pages refer to it");
        else if (shippedIds.has(`${type}:${r.uuid}`)) err(`${rel(f)}/uuid`, `uuid ${r.uuid} is used twice`);
        shippedIds.add(`${type}:${r.uuid}`);
        if (r.shipped !== undefined) err(`${rel(f)}/shipped`, "core sets `shipped`; leave it out");
        for (const k of (own && own.requiredFields) || []) if (r[k] === undefined || r[k] === null || r[k] === "") err(rel(f), `missing required field "${k}"`);
      }
    }
  }
  const opIds = new Set();
  const opScope = {};
  const opVerb = {};
  const opSecurity = {};
  if (m.openapi && existsSync(join(dir, m.openapi))) { const api = readAny(join(dir, m.openapi)); for (const ops of Object.values(api.paths || {})) for (const [verb, op] of Object.entries(ops)) if (op && op.operationId) { opIds.add(op.operationId); opScope[op.operationId] = op["x-hax-scope"] || api["x-hax-scope"] || "site"; opVerb[op.operationId] = verb; opSecurity[op.operationId] = op.security || api.security || []; } }
  // the plugin's own screen (spec/07, Plugin screens): a GET that needs both credentials of its scope. The workbench's
  // Plugins area is system scope; a plugin turned on site by site only (enableScopes: [site]) is configured in Site
  // Settings, Plugins, which calls that site's own operations.
  const adminDoc = checkFile("admin", validators.admin);
  const screenScope = Array.isArray(m.enableScopes) && !m.enableScopes.includes("system") ? "site" : "system";
  if (adminDoc && adminDoc.screen && adminDoc.screen.element) {
    // a screen the plugin draws itself: one of its own admin elements, served from its own assets
    const tag = adminDoc.screen.element;
    const entry = listFiles(join(dir, "registries/elements"), [".json", ".yaml", ".yml"]).map((f) => readAny(f)).find((e) => e && e.tag === tag);
    if (!entry) err(`${m.admin}/screen/element`, `"${tag}" is not in registries/elements`);
    else if (entry.role !== "admin") err(`${m.admin}/screen/element`, `"${tag}" must have role admin (it is ${entry.role})`);
    else if (!String(entry.path).startsWith("frontend/dist/")) err(`${m.admin}/screen/element`, `"${tag}" must be a module this plugin ships under frontend/dist`);
  } else if (adminDoc && adminDoc.screen) {
    const o = adminDoc.screen.operation;
    const scope = screenScope;
    const token = scope === "site" ? "siteTokenHeader" : "userTokenHeader";
    const both = (opSecurity[o] || []).some((req) => req && "bearerAuth" in req && token in req);
    if (!opIds.has(o)) err(`${m.admin}/screen/operation`, `operation "${o}" is not in ${m.openapi || "the plugin's openapi"}`);
    else if (opVerb[o] !== "get") err(`${m.admin}/screen/operation`, `screen operation "${o}" must be a GET (it is ${opVerb[o]})`);
    else if (opScope[o] !== scope) err(`${m.admin}/screen/operation`, scope === "site" ? `screen operation "${o}" must be site scope; a site-only plugin is configured in Site Settings` : `screen operation "${o}" must be system scope; the Plugins area is the system admin's`);
    else if (!both) err(`${m.admin}/screen/operation`, `screen operation "${o}" must require bearerAuth and ${token} together`);
  }
  for (const f of listFiles(join(dir, "registries/dashboard"), [".yaml", ".yml", ".json"])) {
    const d = readAny(f);
    if (!validators.dashboard(d)) { fmt(validators.dashboard.errors).forEach((e) => err(`${rel(f)}${e.path === "/" ? "" : e.path}`, e.message)); continue; }
    const used = [d.badge && d.badge.operation, d.action.kind === "run" ? d.action.operation : null, ...(d.action.sections || []).map((x) => x.operation)].filter(Boolean);
    for (const o of used) if (!opIds.has(o)) err(rel(f), `operation "${o}" is not in ${m.openapi || "the plugin's openapi"}`);
    if (d.action.kind === "screen") {
      const surface = d.surface === "site" ? "site" : "system";
      if (!adminDoc || !adminDoc.screen) err(`${rel(f)}/action`, "opens this plugin's screen, and config/admin.yaml has none");
      else if (surface !== screenScope) err(`${rel(f)}/action`, `this plugin's screen is drawn ${screenScope === "site" ? "in Site Settings; use surface: site" : "in the workbench; use surface: dashboard"}`);
    }
    // a site-surface contribution runs for one site, so it calls that site's operations
    if (d.surface === "site") for (const o of used) if (opIds.has(o) && opScope[o] !== "site") err(rel(f), `operation "${o}" is system scope; a site-surface contribution calls site-scope operations`);
  }
  const cmds = new Set();
  for (const f of listFiles(join(dir, "registries/cli"), [".yaml", ".yml", ".json"])) {
    const c = readAny(f);
    if (!validators.cli(c)) { fmt(validators.cli.errors).forEach((e) => err(`${rel(f)}${e.path === "/" ? "" : e.path}`, e.message)); continue; }
    if (!opIds.has(c.operation)) err(rel(f), `operation "${c.operation}" is not in ${m.openapi || "the plugin's openapi"}`);
    if (cmds.has(c.command)) err(rel(f), `duplicate command "${c.command}"`);
    if (c.alias && cliReserved.has(c.alias)) err(`${rel(f)}/alias`, `alias "${c.alias}" is a core hax command`);
    if (c.alias && cmds.has("alias:" + c.alias)) err(`${rel(f)}/alias`, `alias "${c.alias}" is used twice in this plugin`);
    if (c.alias) cmds.add("alias:" + c.alias);
    cmds.add(c.command);
  }
  for (const f of listFiles(join(dir, "registries/merlin"), [".yaml", ".yml", ".json"])) {
    const d = readAny(f);
    if (d && d.program && d.program.kind === "api" && d.program.operation && !opIds.has(d.program.operation)) err(rel(f), `operation "${d.program.operation}" is not in ${m.openapi || "the plugin's openapi"}`);
  }
  // WebMCP tools (spec/07 7.3): each calls one of the plugin's own operations, no further than its tier allows
  const toolNames = new Set();
  const toolApi = m.openapi && existsSync(join(dir, m.openapi)) ? readAny(join(dir, m.openapi)) : null;
  for (const f of listFiles(join(dir, "registries/webmcp"), [".yaml", ".yml", ".json"])) {
    const d = readAny(f);
    if (!validators.webmcp(d)) { fmt(validators.webmcp.errors).forEach((e) => err(`${rel(f)}${e.path === "/" ? "" : e.path}`, e.message)); continue; }
    webmcpProblems(m.id, d, findOperation(toolApi, d.operation)).forEach((message) => err(rel(f), message));
    if (toolNames.has(d.name)) err(rel(f), `duplicate tool "${d.name}"`);
    toolNames.add(d.name);
  }
  // what the plugin says about itself is translated by key (spec/07, Plugin text in other languages)
  const texts = pluginText(dir);
  for (const f of listFiles(join(dir, "registries/locales"), [".yaml", ".yml", ".json"])) {
    const o = readAny(f);
    if (!validators.locale(o)) { fmt(validators.locale.errors).forEach((e) => err(`${rel(f)}${e.path === "/" ? "" : e.path}`, e.message)); continue; }
    for (const k of Object.keys(o)) {
      const [part, id] = k.split(".");
      if (!["plugin", "mail", "settings", "admin", "dashboard", "cli", "merlin"].includes(part) || Object.hasOwn(texts, k)) continue;
      const entries = ["dashboard", "cli", "merlin"].includes(part);
      if (entries && !Object.keys(texts).some((t) => t.startsWith(`${part}.${id}.`))) err(`${rel(f)}/${k}`, `no ${part} entry "${id}" in this plugin`);
      else err(`${rel(f)}/${k}`, entries ? `${k} does not name a text in that ${part} entry` : `${k} does not name a text of this plugin`);
    }
  }
  const settingsPath = m.settings && join(dir, m.settings);
  if (settingsPath && existsSync(settingsPath)) {
    const v = extValidator("settings", "@haxtheweb/hax-schema/schema/haxProperties.schema.json", "#/properties/settings");
    if (!v) warn(m.settings, "@haxtheweb/hax-schema not installed; settings not validated");
    else if (!v(readJson(settingsPath))) fmt(v.errors).forEach((e) => err(`${m.settings}${e.path === "/" ? "" : e.path}`, e.message));
  }
  // audit requirements: category, icon, README
  if (!m.category) err("/category", "category is required (use \"other\" when none fits)");
  else if (!knownCategories.has(m.category)) warn("/category", `unknown category "${m.category}" (open vocabulary)`);
  if (!m.icon) err("/icon", "icon is required (an iconset name or a path in the plugin)");
  else if (!m.icon.includes(":") && !existsSync(join(dir, m.icon))) err("/icon", `icon file not found: ${m.icon}`);
  const readme = (m.docs && m.docs.readme) || "README.md";
  if (!existsSync(join(dir, readme))) err("/docs/readme", `README not found: ${readme}`);
  const agents = (m.docs && m.docs.agents) || "AGENTS.md";
  if (!existsSync(join(dir, agents))) err("/docs/agents", `AGENTS.md not found: ${agents} (agents are the primary authors and maintainers; it is required like the README)`);
  if (m.docs && m.docs.prompts) {
    const pp = join(dir, m.docs.prompts);
    if (!existsSync(pp)) err("/docs/prompts", `file not found: ${m.docs.prompts}`);
    else {
      const pd = readAny(pp);
      if (!validators.prompts(pd)) fmt(validators.prompts.errors).forEach((e) => err(`${m.docs.prompts}${e.path === "/" ? "" : e.path}`, e.message));
      else for (const [i, pr] of pd.prompts.entries()) if (pr.skill && !(m.skills || []).some((k) => k.name === pr.skill)) err(`${m.docs.prompts}/prompts/${i}/skill`, `unknown skill "${pr.skill}"`);
    }
  }
  // full user records need export and delete for whatever the plugin keeps outside personalData stores
  // implementing a core contract: every operation must be present in each runtime's entry
  const coreContracts = parse(readFileSync(join(root, "schema/core-contracts.yaml"), "utf8")).contracts;
  const implNames = (m.implements || []).map((e) => (typeof e === "string" ? e : e.name));
  for (const [i, e] of (m.implements || []).entries()) {
    const n = typeof e === "string" ? e : e.name;
    const def = coreContracts[n];
    if (def && def.dispatch === "accepts" && !(e && e.accepts)) err(`/implements/${i}`, `${n} dispatches by file type: list the extensions you convert ({ name: ${n}, accepts: [.ext] })`);
    if (e && e.accepts && def && def.dispatch !== "accepts") err(`/implements/${i}/accepts`, `${n} does not dispatch by file type`);
    // core answers its own file types (import.file `core`); a plugin cannot take one over (spec/03)
    for (const x of (e && e.accepts) || []) if (def && (def.core || []).includes(String(x).toLowerCase())) err(`/implements/${i}/accepts`, `core imports ${x} files itself; a plugin cannot replace a core importer (spec/03)`);
    if (def && def.dispatch === "provides" && !(e && e.provides)) err(`/implements/${i}`, `${n} dispatches by named result: list what you provide ({ name: ${n}, provides: [area.result] })`);
    if (e && e.provides && def && def.dispatch !== "provides") err(`/implements/${i}/provides`, `${n} does not dispatch by named result`);
    // a contract the caller chooses an implementer for (import.platform) is offered to people on the import screens,
    // the CLI and MCP: each implementer says what it asks for, so no surface has to know a plugin to build its form
    if (def && def.dispatch === "chosen" && !(e && e.input)) err(`/implements/${i}`, `${n} is chosen by the caller: say what to ask for ({ name: ${n}, input: [url, upload] })`);
    for (const k of ["input", "uploads", "surfaces"]) if (e && e[k] && def && def.dispatch !== "chosen") err(`/implements/${i}/${k}`, `${n} is not chosen by the caller`);
    if (e && e.uploads && !(e.input || []).some((v) => v !== "url")) err(`/implements/${i}/uploads`, "uploads lists file types for upload, html or xml input; this entry asks for no file");
    if (def && ["chosen", "picked"].includes(def.dispatch) && m.hidden === true) err(`/implements/${i}`, `${n} is chosen by people, and a hidden plugin is never offered: drop hidden or the contract`);
  }
  for (const c of implNames) {
    const def = coreContracts[c];
    if (!def) continue; // a plugin-defined contract; checked against its definer when that plugin is present
    // an optional operation (core-contracts `optional`) is checked only where the plugin has it
    for (const op of def.operations.filter((o) => !(def.optional || []).includes(o))) for (const [rt, entry] of Object.entries(m.entry || {})) {
      const f = join(dir, entry); if (!existsSync(f)) continue;
      const code = readFileSync(f, "utf8");
      const phpName = c.split(/[.-]/).map((x, i) => (i ? x[0].toUpperCase() + x.slice(1) : x)).join("") + op[0].toUpperCase() + op.slice(1);
      const found = rt === "php" ? code.includes(`function ${phpName}`) : code.includes(`"${c}"`) && new RegExp(`\\b${op}\\b`).test(code);
      if (!found) err(`/implements`, `implements ${c} but ${entry} has no ${rt === "php" ? phpName : `contracts["${c}"].${op}`}`);
    }
  }
  // where it can be turned on (spec/03): what the manifest says elsewhere has to fit its enableScopes
  if (Array.isArray(m.enableScopes)) {
    const sc = m.enableScopes;
    if ((m.capabilities || []).includes("sites:read") && !sc.includes("system")) err("/enableScopes", "sites:read works in the system engine only (spec/13 section 4a), and enableScopes does not include system");
    if (m.everySite === true && !sc.includes("site")) err("/everySite", "everySite turns the plugin on site by site, and enableScopes does not include site");
    if (!sc.includes("system") && m.settingsScope && m.settingsScope !== "site") err("/settingsScope", `a plugin turned on only for sites keeps its settings per site: settingsScope must be site, not ${m.settingsScope}`);
    if (!sc.includes("site") && m.settingsScope && m.settingsScope !== "system") err("/settingsScope", `a plugin turned on only for the system keeps system settings: settingsScope must be system, not ${m.settingsScope}`);
    if (m.required === true && sc.length < 2) err("/enableScopes", "a required plugin is on everywhere: leave enableScopes out");
    for (const [i, f] of (m.enableOptions || []).entries()) for (const s of f.scopes || []) if (!sc.includes(s)) warn(`/enableOptions/${i}/scopes`, `asked when turned on for ${s}, which enableScopes does not include`);
    for (const [i, h] of (m.hooks || []).entries()) for (const s of (h && h.scopes) || []) if (!sc.includes(s)) warn(`/hooks/${i}/scopes`, `runs only in ${s}, which enableScopes does not include`);
  }
  if ((m.capabilities || []).includes("users:full")) for (const c of ["privacy.export", "privacy.delete"]) if (!implNames.includes(c)) err("/implements", `users:full requires implementing ${c}`);
  // schedules: handlers must exist in each runtime entry
  for (const [i, j] of (m.schedules || []).entries()) for (const [rt, entry] of Object.entries(m.entry || {})) {
    const f = join(dir, entry);
    if (existsSync(f) && !readFileSync(f, "utf8").includes(j.handler)) err(`/schedules/${i}/handler`, `handler "${j.handler}" not found in ${entry}`);
  }
  // hooks: every subscription has a handler in each runtime the plugin ships (spec/13 section 3): a Node entry names
  // the hook as a key; a PHP class has the method camel-cased across "." and "-". The entry's folder is searched, so
  // handlers kept in a helper file next to it count.
  if (m.kind !== "pack") for (const [rt, entry] of Object.entries(m.entry || {})) {
    const f = join(dir, entry);
    if (!existsSync(f)) continue;
    const files = (d) => (existsSync(d) ? readdirSync(d).flatMap((n) => (statSync(join(d, n)).isDirectory() ? files(join(d, n)) : [join(d, n)])) : []);
    const code = files(dirname(f)).filter((x) => (rt === "php" ? /\.php$/ : /\.(m?js|cjs)$/).test(x)).map((x) => readFileSync(x, "utf8")).join("\n");
    for (const [i, h] of (m.hooks || []).entries()) {
      const php = h.name.split(/[.-]/).map((x, k) => (k ? x[0].toUpperCase() + x.slice(1) : x)).join("");
      const found = rt === "php" ? new RegExp(`function\\s+${php}\\s*\\(`).test(code) : code.includes(`"${h.name}"`) || code.includes(`'${h.name}'`) || code.includes(`\`${h.name}\``);
      if (!found) err(`/hooks/${i}`, `subscribes to ${h.name} but ${entry} has no ${rt === "php" ? `method ${php}` : `hooks["${h.name}"]`}`);
    }
  }
  // tests: required unless explicitly untested; code-free packs are exempt
  const testsDir = join(dir, m.tests || "tests");
  // backend code needs executable cases; front-end-only plugins (theme and element packs) are tested where elements are
  const hasCode = Object.keys(m.entry || {}).length;
  if (!hasCode && listFiles(join(dir, "frontend/dist"), [".js", ".mjs"]).length && m.untested !== true && !existsSync(join(dir, "test"))) warn("/tests", "front-end code without tests: add element tests (web-test-runner, as in the webcomponents monorepo) or set untested: true");
  // a file holding only commented-out stubs parses to null and does not count as tests
  const caseFiles = listFiles(join(testsDir, "cases"), [".yaml", ".yml"]).filter((f) => readAny(f) != null);
  if (m.untested === true) { if (caseFiles.length) warn("/untested", "untested is true but test cases exist; remove the flag"); }
  else if (hasCode && !caseFiles.length) err("/tests", `no test cases in ${m.tests || "tests"}/cases; add tests or set untested: true (shown as untested)`);
  for (const f of caseFiles) {
    const doc = readAny(f);
    if (!validators.testCases(doc)) { fmt(validators.testCases.errors).forEach((e) => err(`${rel(f)}${e.path === "/" ? "" : e.path}`, e.message)); continue; }
    const fires = new Set([...Object.keys(ownHooks), ...[...knownHooks].filter((n) => hookContracts[n] && hookContracts[n].definedBy === m.id)]);
    for (const [i, c] of doc.entries()) if (c.hook && !(m.hooks || []).some((h) => h.name === c.hook) && !fires.has(c.hook)) err(`${rel(f)}/${i}/hook`, `case tests "${c.hook}" but the plugin neither subscribes to it nor defines it`);
  }
  for (const [i, sc] of (m.screenshots || []).entries()) if (!existsSync(join(dir, sc.src))) err(`/screenshots/${i}/src`, `file not found: ${sc.src}`);
  for (const [i, tg] of (m.tags || []).entries()) if (derivedTagNames.includes(tg)) err(`/tags/${i}`, `"${tg}" is a derived tag; it is computed from the manifest and cannot be set by hand`);
  // skills
  const skillSeen = new Set();
  for (const [i, sk] of (m.skills || []).entries()) {
    const where = `/skills/${i}`;
    if (m.id && !sk.name.startsWith(m.id + "-")) err(`${where}/name`, `skill "${sk.name}" must start with the plugin id "${m.id}-"`);
    if (skillSeen.has(sk.name)) err(`${where}/name`, `duplicate skill "${sk.name}"`);
    skillSeen.add(sk.name);
    const sdir = join(dir, "skills", sk.name);
    const md = join(sdir, "SKILL.md");
    if (!existsSync(md)) { err(where, `skills/${sk.name}/SKILL.md not found`); continue; }
    const fm = frontmatter(readFileSync(md, "utf8"));
    if (!fm) { err(where, `skills/${sk.name}/SKILL.md has no YAML frontmatter`); continue; }
    if (fm.name !== sk.name) err(where, `SKILL.md name "${fm.name}" must equal the folder "${sk.name}"`);
    if (!fm.description) err(where, `SKILL.md needs a description`);
    if (/\/(home|Users)\/|[A-Z]:\\/.test(readFileSync(md, "utf8"))) err(where, "skill contains a machine-specific path; published skills must stay generic");
    const walk = (d, pre = "") => readdirSync(d).flatMap((f) => (statSync(join(d, f)).isDirectory() ? walk(join(d, f), `${pre}${f}/`) : [`${pre}${f}`]));
    if (sk.audience !== "developer") for (const f of walk(sdir)) if (!/\.(md|json|txt)$/.test(f)) err(where, `published skills may only contain .md, .json or .txt files (found ${f})`);
  }
  for (const f of existsSync(join(dir, "skills")) ? readdirSync(join(dir, "skills")) : []) if (!skillSeen.has(f)) warn(`skills/${f}`, "skill folder not declared in the manifest; it will not be published");
  if (m.settings && existsSync(join(dir, m.settings))) {
    const dp = join(dir, dirname(m.settings), "settings.defaults.json");
    if (existsSync(dp)) {
      const props = new Set((readJson(join(dir, m.settings)).configure || []).map((f) => f.property));
      for (const k of Object.keys(readJson(dp))) if (!props.has(k)) err(rel(dp), `default for "${k}", which is not a field in ${m.settings}`);
    }
  }
  for (const [i, e] of (m.egress || []).entries()) if (typeof e === "object" && e.any) note(`/egress/${i}`, `reaches any public host (${e.reason}); core still refuses private and link-local addresses, and deployments may refuse the plugin`);
  for (const [i, e] of (m.egress || []).entries()) if (typeof e === "object" && e.input && !(m.implements || []).length) err(`/egress/${i}`, "egress { input: url } opens the host of a contract call's input URL; the plugin implements no contract");
  for (const [i, e] of (m.egress || []).entries()) if (typeof e === "object" && !e.any && !e.input) {
    const f = m.settings && existsSync(join(dir, m.settings)) ? (readJson(join(dir, m.settings)).configure || []).find((x) => x.property === e.setting) : null;
    if (!f) err(`/egress/${i}`, `egress setting "${e.setting}" is not a field in the settings form`);
    else note(`/egress/${i}`, `destinations come from the "${e.setting}" setting: admins choose where data goes, and deployments may forbid that`);
  }
  // ctx.mail (spec/13) sends to a settings field marked x-mail-recipients and nowhere else
  const mailFields = (m.settings && existsSync(join(dir, m.settings)) ? readJson(join(dir, m.settings)).configure || [] : []).filter((f) => f["x-mail-recipients"] !== undefined);
  if ((m.capabilities || []).includes("mail:send") && !mailFields.length) err("/capabilities", "mail:send needs a settings field with x-mail-recipients: true; it says who gets the mail (spec/13, ctx.mail)");
  for (const s of m.schedules || []) if (typeof s.cron === "string" && !isCron(s.cron)) err(`/schedules/${s.id}`, `"${s.cron}" is not a five-field cron expression (spec/06, Scheduled jobs)`);
  if (m.mailText && !(m.capabilities || []).includes("mail:send")) err("/mailText", "mailText is what a plugin writes in mail, which needs the mail:send capability");
  for (const f of mailFields) {
    if (f["x-mail-recipients"] !== true || !["textfield", "textarea"].includes(f.inputMethod)) err(m.settings, `x-mail-recipients on "${f.property}" must be true, on a textfield or textarea`);
    if (!(m.capabilities || []).includes("mail:send")) err(m.settings, `"${f.property}" has x-mail-recipients, which needs the mail:send capability`);
    note(m.settings, `sends mail to the addresses in "${f.property}"`);
  }
  // x-secret-egress (spec/07): which egress hosts a secret field's value may travel to
  if (m.settings && existsSync(join(dir, m.settings))) {
    const egress = m.egress || [];
    const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
    const broad = egress.length > 1 || egress.some((e) => typeof e === "object" && (e.any || e.input));
    for (const [i, f] of (readJson(join(dir, m.settings)).configure || []).entries()) {
      const where = `${m.settings}/configure/${i}`;
      if (f["x-secret-egress"] !== undefined) {
        if (!f["x-secret"]) err(where, `"${f.property}" has x-secret-egress but is not x-secret`);
        else if (!Array.isArray(f["x-secret-egress"]) || !f["x-secret-egress"].length) err(where, `x-secret-egress on "${f.property}" must be a non-empty list of egress entries`);
        else for (const e of f["x-secret-egress"]) if (!egress.some((x) => same(x, e))) err(where, `x-secret-egress on "${f.property}" names ${JSON.stringify(e)}, which is not in the manifest's egress`);
      } else if (f["x-secret"] && broad) {
        warn(where, `secret "${f.property}" may be sent to any of the plugin's egress hosts; name the one it belongs to with x-secret-egress`);
      }
    }
  }
  if (m.entities && existsSync(join(dir, m.entities))) for (const [type, meta] of Object.entries(readAny(join(dir, m.entities)).metadata || {})) {
    for (const [i, f] of (meta.form || []).entries()) if (!(meta.fields || {})[f.property]) err(`${m.entities}/metadata/${type}/form/${i}`, `"${f.property}" is not a declared ${type} metadata field`);
  }
  if (m.privacy && m.privacy.consentSetting) {
    const f = m.settings && existsSync(join(dir, m.settings)) ? (readJson(join(dir, m.settings)).configure || []).find((x) => x.property === m.privacy.consentSetting) : null;
    if (!f) err("/privacy/consentSetting", `"${m.privacy.consentSetting}" is not a field in the settings form`);
    else if (f.inputMethod !== "boolean") err("/privacy/consentSetting", `"${m.privacy.consentSetting}" must be a boolean field`);
  }
  // every hook, operation, contract operation and schedule has an "Implements ..." docblock in each runtime (spec/02)
  for (const x of missingDocblocks(dir, m)) err("/docs", `${x} (see scripts/plugin-docs.mjs for the convention)`);
  return { file: manifestPath, errors, warnings, notes, derivedTags: derivedTags(m, dir) };
}

const reports = [];
for (const t of targets) {
  const p = resolve(t);
  const manifest = existsSync(p) && statSync(p).isDirectory() ? join(p, "plugin.yaml") : p;
  if (!existsSync(manifest)) { reports.push({ file: manifest, errors: [{ path: "/", message: "plugin.yaml not found" }], warnings: [] }); continue; }
  reports.push(validatePlugin(manifest));
}
const failed = reports.some((r) => r.errors.length || (strict && r.warnings.length));
if (asJson) console.log(JSON.stringify(reports, null, 2));
else {
  for (const r of reports) {
    console.log(`${r.errors.length ? "FAIL" : "PASS"} ${r.file}${r.derivedTags && r.derivedTags.length ? `  [${r.derivedTags.join(", ")}]` : ""}`);
    r.errors.forEach((e) => console.log(`  error   ${e.path}: ${e.message}`));
    r.warnings.forEach((w) => console.log(`  warning ${w.path}: ${w.message}`));
    (r.notes || []).forEach((n) => console.log(`  note    ${n.path}: ${n.message}`));
  }
}
// exit once what was printed has been handed over: exiting at once cuts a long --json report off at the pipe's
// buffer, and not exiting at all leaves the process waiting on a backend adapter's child process
process.stdout.write("", () => process.exit(failed ? 1 : 0));
