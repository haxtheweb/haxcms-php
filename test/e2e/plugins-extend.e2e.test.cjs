// Same spec as haxcms-nodejs test/e2e/plugins-extend.e2e.test.cjs (keep the two in step;
// the backend differences live in helpers/flows.cjs).
"use strict";

// E2E test: turning a plugin on and off with what it requires, and using it
// (PRAW hax-testing runbook rows I2, I3, I4 and I9; haxtheweb/issues#3508).
//
// Flow: boot isolated runtime (JWT auth ENABLED) -> login -> System Settings,
// Plugins (?admin=admin-plugins), then:
//
//   I2  turn on "Import from Astro". Review lists the two plugins it requires
//       (Import front matter, Import source) as turned on too; Save changes.
//       All three are on, through the API.
//   I4  the dashboard's contributions now offer the Astro importer.
//   I9  import a small Starlight site (the zip from the plugin's own test
//       cases) through the importer: a site with its pages comes back.
//   I3  turn Astro off. Review offers the two it no longer needs under
//       "No longer needed (optional)", each switch reading "Keep <plugin> on"
//       and switched on (haxtheweb/issues#3542 H1); switch both off, Save
//       changes. All three are off, and the importer is no longer offered or
//       accepted.
//
// Constraints honored: CommonJS (.cjs), require(), globalThis (not window),
// node:test + node:assert/strict.

const test = require("node:test");
const assert = require("node:assert/strict");
const axios = require("axios");
const fs = require("fs");
const path = require("path");
const yaml = require("js-yaml");

const {
  setupE2ERuntime,
  teardownE2ERuntime,
  launchBrowser,
  newPage,
  createResponseCollector,
  waitFor,
  patchHaxcmsRootForHarness,
  loginViaUI,
  clickByRole,
  byRole,
  PLUGIN_SPEC_DIR,
} = require("./helpers");

const ASTRO = "importer-astro";
const REQUIRED = ["import-frontmatter", "import-source"];
const CASES = path.join(
  PLUGIN_SPEC_DIR,
  "optional-plugins",
  ASTRO,
  "tests",
  "cases",
  "astro.yaml",
);

let runtime = null;
let browser = null;
let page = null;
let collector = null;

test.before(
  async () => {
    runtime = await setupE2ERuntime();
    patchHaxcmsRootForHarness(runtime);
    browser = await launchBrowser();
    page = await newPage(browser);
    collector = createResponseCollector(page);
  },
  { timeout: 120000 },
);

test.after(
  async () => {
    if (collector) {
      try {
        collector.detach();
      } catch {
        /* ignore */
      }
    }
    if (browser) {
      try {
        await browser.close();
      } catch {
        /* ignore */
      }
    }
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

async function systemApi(method, suffix, data, headers) {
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
    headers: Object.assign(
      {
        Authorization: "Bearer " + runtime.jwt,
        "X-HAXCMS-User-Token": userToken,
      },
      headers || {},
    ),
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
  const out = {};
  list.forEach((p) => {
    out[p.id] = !!(p.enabled || p.on || p.state === "enabled");
  });
  return out;
}

async function openPlugins(switchName) {
  await page.goto(runtime.baseUrl + "/?admin=admin-plugins", {
    waitUntil: "domcontentloaded",
    timeout: 30000,
  });
  const ready = await waitFor(
    async () => byRole(page, "switch", switchName),
    45000,
  );
  return ready;
}

// The text of the open review in the Extend panel.
async function reviewText() {
  return page.evaluate(() => {
    const walk = (root) => {
      const hit = root.querySelector("haxcms-system-extend");
      if (hit) {
        return hit;
      }
      for (const e of root.querySelectorAll("*")) {
        if (e.shadowRoot) {
          const f = walk(e.shadowRoot);
          if (f) {
            return f;
          }
        }
      }
      return null;
    };
    const ext = walk(document);
    return ext && ext.shadowRoot ? ext.shadowRoot.textContent : "";
  });
}

async function saveChanges() {
  await clickByRole(page, "button", "Review and save");
  const confirm = await waitFor(
    async () => byRole(page, "button", "Save changes"),
    10000,
  );
  assert.ok(confirm, "the review asks to Save changes");
}

test(
  "a plugin turns on with what it requires, imports, and turns off with what it no longer needs",
  { timeout: 360000 },
  async (t) => {
    await loginViaUI(page, collector, runtime.baseUrl);
    // start with Astro and what it requires off: a fresh install has them
    // off; a shared one (haxcms-php's suite) may keep them from a run that
    // stopped part way
    let states = await pluginStates();
    for (const id of [ASTRO].concat(REQUIRED)) {
      if (states[id]) {
        const off = await systemApi("POST", "plugins/" + id + "/disable", {});
        assert.strictEqual(off.status, 200, id + " turned off before the run");
      }
    }
    states = await pluginStates();
    [ASTRO].concat(REQUIRED).forEach((id) => {
      assert.strictEqual(states[id], false, id + " starts off");
    });

    // --- I2: on, with what it requires ---------------------------------
    assert.ok(
      await openPlugins("Turn on Import from Astro"),
      "System Settings opened on Plugins",
    );
    await clickByRole(page, "switch", "Turn on Import from Astro");
    await saveChanges();
    const review = await reviewText();
    assert.ok(
      /Import front matter/.test(review) && /Import source/.test(review),
      "the review lists the two plugins Astro requires",
    );
    await clickByRole(page, "button", "Save changes");
    const on = await waitFor(async () => {
      const s = await pluginStates();
      return s[ASTRO] && REQUIRED.every((id) => s[id]) ? s : null;
    }, 30000);
    assert.ok(on, "Astro and the two plugins it requires are on");

    // --- I4: offered ----------------------------------------------------
    const contributions = await systemApi("GET", "plugins/contributions");
    assert.strictEqual(contributions.status, 200, "GET contributions");
    assert.ok(
      JSON.stringify(contributions.data).indexOf(ASTRO) !== -1,
      "the dashboard's contributions offer the Astro importer",
    );

    // --- I9: import a Starlight site -------------------------------------
    const cases = yaml.load(fs.readFileSync(CASES, "utf8"));
    const zipCase = cases.find((c) => /Starlight/.test(c.title));
    const b64 = zipCase.run.steps[0].contract.input.files[0].data;
    const form = new FormData();
    form.append(
      "upload",
      new Blob([Buffer.from(b64, "base64")], { type: "application/zip" }),
      "trail-docs.zip",
    );
    const imported = await systemApi("POST", "site/import/astro", form);
    t.diagnostic(
      "[plugins] import " +
        imported.status +
        " " +
        JSON.stringify(imported.data).slice(0, 300),
    );
    assert.strictEqual(imported.status, 200, "the Astro import ran");
    const body = JSON.stringify(imported.data);
    assert.ok(
      body.indexOf("Getting Started") !== -1 &&
        body.indexOf("Rope work") !== -1,
      "the import brought the Starlight pages",
    );

    // --- I3: off, offering what it no longer needs -----------------------
    assert.ok(
      await openPlugins("Turn off Import from Astro"),
      "Plugins reopened, Astro on",
    );
    await clickByRole(page, "switch", "Turn off Import from Astro");
    await saveChanges();
    const picks = await page.$$('::-p-aria([role="switch"])');
    const releasable = await page.evaluate(() => {
      const walk = (root, acc) => {
        root
          .querySelectorAll('[data-testid="haxcms-system-extend-release-pick"]')
          .forEach((el) => acc.push(el));
        for (const e of root.querySelectorAll("*")) {
          if (e.shadowRoot) {
            walk(e.shadowRoot, acc);
          }
        }
        return acc;
      };
      return walk(document, []).map((el) => ({
        text: (el.closest("li") || el).textContent.replace(/\s+/g, " "),
        checked:
          el.getAttribute("aria-checked") === "true" ||
          el.checked === true ||
          el.value === true,
      }));
    });
    t.diagnostic("[plugins] release picks " + JSON.stringify(releasable));
    assert.strictEqual(
      releasable.length,
      2,
      "the review offers the two plugins Astro no longer needs",
    );
    // each switch is "Keep <plugin> on" and starts on: turning it off is
    // the optional choice (haxtheweb/issues#3542 H1)
    assert.ok(
      releasable.every((r) => r.checked),
      "they are offered switched on (kept)",
    );
    assert.ok(
      /No longer needed/.test(await reviewText()),
      'the review says "No longer needed (optional)"',
    );
    await page.evaluate(() => {
      const walk = (root, acc) => {
        root
          .querySelectorAll('[data-testid="haxcms-system-extend-release-pick"]')
          .forEach((el) => acc.push(el));
        for (const e of root.querySelectorAll("*")) {
          if (e.shadowRoot) {
            walk(e.shadowRoot, acc);
          }
        }
        return acc;
      };
      // switching each off releases it with Astro
      walk(document, []).forEach((el) => el.click());
    });
    await clickByRole(page, "button", "Save changes");
    const off = await waitFor(async () => {
      const s = await pluginStates();
      return !s[ASTRO] && REQUIRED.every((id) => !s[id]) ? s : null;
    }, 30000);
    assert.ok(off, "Astro and the two it no longer needs are off");
    const refused = await systemApi("POST", "site/import/astro", form);
    assert.notStrictEqual(
      refused.status,
      200,
      "the importer is no longer accepted once off",
    );
    states = await pluginStates();
    t.diagnostic("[plugins] final " + JSON.stringify(states));
  },
);
