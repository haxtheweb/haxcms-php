// Same spec as haxcms-nodejs test/e2e/importers.e2e.test.cjs (keep the two in step;
// the backend differences live in helpers/flows.cjs).
"use strict";

// E2E test: the importer plugins other than Astro (PRAW hax-testing runbook
// row I9; haxtheweb/issues#3520). plugins-extend walks Astro through the
// Plugins screen; this takes each of the others through the system API, as
// the dashboard does:
//   1. turned on with the plugins it depends on, it is offered
//      (plugins/contributions)
//   2. its own sample (the plugin spec's test case or fixture) imports into
//      a new site through POST /system/api/v1/site/import/<platform>
//   3. turned off, it is no longer offered and the import is refused
// ELMS:LN imports from a published site's address only (no upload), so it
// needs a reachable ELMS:LN site; its conversion runs in the plugin spec's
// own cases. The same file runs on haxcms-php (helpers/flows.cjs).

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("fs-extra");
const path = require("path");
const axios = require("axios");
const yaml = require("js-yaml");

const {
  setupE2ERuntime,
  teardownE2ERuntime,
  PLUGIN_SPEC_DIR,
} = require("./helpers");

const OPTIONAL = path.join(PLUGIN_SPEC_DIR, "optional-plugins");

// each importer and where its sample comes from
const IMPORTERS = [
  { id: "importer-jekyll", from: "case", file: "jekyll.yaml" },
  { id: "importer-hugo", from: "case", file: "hugo.yaml" },
  { id: "importer-grav", from: "case", file: "grav.yaml" },
  {
    id: "importer-cartridge",
    from: "fixture",
    file: "canvas-no-modules.imscc",
  },
  {
    id: "importer-wordpress",
    from: "fixture",
    file: "garden.xml",
    // "wordpress" alone is core's own importer, which reads a live site
    platform: "importer-wordpress",
  },
];

let runtime = null;

test.before(
  async () => {
    runtime = await setupE2ERuntime();
  },
  { timeout: 120000 },
);

test.after(
  async () => {
    if (runtime) {
      try {
        await teardownE2ERuntime(runtime);
      } catch {
        /* ignore */
      }
    }
  },
  { timeout: 60000 },
);

async function systemApi(method, suffix, data) {
  const ct = await axios.post(
    runtime.baseUrl + "/system/api/v1/session/connection-test",
    {},
    {
      headers: { Authorization: "Bearer " + runtime.jwt },
      validateStatus: () => true,
    },
  );
  const userToken = ct.data && ct.data.userToken ? ct.data.userToken : "";
  return axios({
    method,
    url: runtime.baseUrl + "/system/api/v1/" + suffix,
    data,
    headers: {
      Authorization: "Bearer " + runtime.jwt,
      "X-HAXCMS-User-Token": userToken,
    },
    validateStatus: () => true,
    maxBodyLength: Infinity,
  });
}

// id -> enabled, from GET /system/api/v1/plugins
async function pluginStates() {
  const res = await systemApi("GET", "plugins");
  assert.strictEqual(res.status, 200, "GET plugins");
  const list = Array.isArray(res.data.data)
    ? res.data.data
    : res.data.data.plugins || res.data.data.items || [];
  const states = {};
  list.forEach((p) => {
    states[p.id] = !!(p.enabled || p.on || p.state === "enabled");
  });
  return states;
}

// the plugins an importer depends on, from its plugin.yaml
function dependencies(id) {
  const manifest = yaml.load(
    fs.readFileSync(path.join(OPTIONAL, id, "plugin.yaml"), "utf8"),
  );
  return Array.isArray(manifest.dependencies) ? manifest.dependencies : [];
}

// the importer's own sample: { name, bytes }
function sample(importer) {
  if (importer.from === "fixture") {
    const file = path.join(
      OPTIONAL,
      importer.id,
      "tests",
      "fixtures",
      importer.file,
    );
    return { name: importer.file, bytes: fs.readFileSync(file) };
  }
  const cases = yaml.load(
    fs.readFileSync(
      path.join(OPTIONAL, importer.id, "tests", "cases", importer.file),
      "utf8",
    ),
  );
  for (const c of cases) {
    const steps = (c.run && c.run.steps) || [];
    const input = steps[0] && steps[0].contract && steps[0].contract.input;
    const files = input && Array.isArray(input.files) ? input.files : [];
    if (files.length && files[0].data && /\.zip$/.test(files[0].name || "")) {
      return {
        name: files[0].name,
        bytes: Buffer.from(files[0].data, "base64"),
      };
    }
  }
  throw new Error("no zip sample in " + importer.file);
}

async function offered(id) {
  const res = await systemApi("GET", "plugins/contributions");
  assert.strictEqual(res.status, 200, "GET contributions");
  return JSON.stringify(res.data).indexOf(id) !== -1;
}

async function importSample(importer) {
  const s = sample(importer);
  const form = new FormData();
  form.append("upload", new Blob([s.bytes]), s.name);
  return systemApi(
    "POST",
    "site/import/" +
      (importer.platform || importer.id.replace(/^importer-/, "")),
    form,
  );
}

for (const importer of IMPORTERS) {
  test(
    importer.id + " imports its sample when on, and is gone when off (I9)",
    { timeout: 180000 },
    async (t) => {
      const needs = dependencies(importer.id);
      const before = await pluginStates();
      assert.ok(importer.id in before, importer.id + " is installed");
      // 1. on, with what it depends on
      for (const id of needs.concat([importer.id])) {
        if (!before[id]) {
          const on = await systemApi("POST", "plugins/" + id + "/enable", {});
          assert.strictEqual(on.status, 200, id + " turned on");
        }
      }
      assert.ok(await offered(importer.id), importer.id + " is offered");
      // 2. its sample becomes a site
      const imported = await importSample(importer);
      t.diagnostic(
        "[importers] " +
          importer.id +
          " " +
          imported.status +
          " " +
          JSON.stringify(imported.data).slice(0, 200),
      );
      assert.strictEqual(imported.status, 200, importer.id + " import ran");
      const data = imported.data && imported.data.data;
      const items = data && Array.isArray(data.items) ? data.items : [];
      assert.ok(items.length > 0, importer.id + " brought pages");
      assert.ok(
        items.every((item) => typeof item.title === "string" && item.title),
        "every imported page has a title",
      );
      // 3. off: not offered, import refused
      for (const id of [importer.id].concat(needs)) {
        if (!before[id]) {
          const off = await systemApi("POST", "plugins/" + id + "/disable", {});
          assert.strictEqual(off.status, 200, id + " turned off");
        }
      }
      assert.ok(
        !(await offered(importer.id)),
        importer.id + " is no longer offered",
      );
      const refused = await importSample(importer);
      assert.notStrictEqual(
        refused.status,
        200,
        "the import is refused once " + importer.id + " is off",
      );
    },
  );
}

test("importer-elmsln imports a published ELMS:LN site (I9)", (t) => {
  t.skip(
    "ELMS:LN imports from a site address only; its conversion runs in the plugin spec's own cases",
  );
});
