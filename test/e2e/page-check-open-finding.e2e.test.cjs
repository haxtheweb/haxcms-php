// Same spec as haxcms-nodejs test/e2e/page-check-open-finding.e2e.test.cjs (keep the two in step;
// the backend differences live in helpers/flows.cjs).
"use strict";

// E2E test: the editor's page check opens a finding from view mode on the
// first click (haxtheweb/issues#3437, webcomponents PR #1662).
//
// Flow: boot isolated runtime (JWT auth ENABLED) -> login -> create
// HAXSITEAUTOMATEDTESTING -> add a long page whose image, far down the page,
// has a file name for alt -> open that page while viewing -> wait for the
// page check badge to say there is something to fix -> open its menu and
// click the image finding ONCE. Expected: edit mode is on, the image is the
// active block and on screen, and focus is in its Alternative text field.
//
// Entering edit mode imports the page into hax-body after a tick and a
// frame, then swaps it in and puts the scroll position back, and the
// settings form can stamp twice; the first click used to land before all of
// that and stop short. This guards that timing.
//
// The page check ships in @haxtheweb/haxcms-elements after webcomponents
// PR #1662. A HAX build without it has no #auditbutton; the test then skips
// and says so, and runs for real once the build has it.
//
// Constraints honored: CommonJS (.cjs), require(), globalThis (not window),
// NO optional chaining, node:test + node:assert/strict.

const test = require("node:test");
const assert = require("node:assert/strict");
const axios = require("axios");

const {
  setupE2ERuntime,
  teardownE2ERuntime,
  launchBrowser,
  newPage,
  createResponseCollector,
  FIXED_SITE_NAME,
  waitFor,
  patchHaxcmsRootForHarness,
  relocateCreatedSite,
  loginViaUI,
  createSiteViaUI,
  SITE_URL_DIR,
  fetchSiteToken,
} = require("./helpers");

const EXPECTED_SITE_NAME = FIXED_SITE_NAME.toLowerCase();
const SITES_DIR = "_sites";

const LONG_PAGE = {
  title: "Page check page",
  slug: "page-check-page",
  content:
    "<h2>Top of the page</h2>" +
    "<p>Filler paragraph text that takes up room on the page.</p>".repeat(60) +
    '<media-image source="files/kit.png" alt="kit.png"></media-image>' +
    "<p>After the image.</p>",
};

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

// the site token, from the API as the editor gets it (same on both backends)
let cachedSiteToken = null;
async function getSiteToken() {
  if (!cachedSiteToken) {
    cachedSiteToken = await fetchSiteToken(runtime, EXPECTED_SITE_NAME);
  }
  return cachedSiteToken;
}

async function siteApi(method, suffix, body) {
  return axios({
    method,
    url:
      runtime.baseUrl +
      "/" +
      SITE_URL_DIR +
      "/" +
      EXPECTED_SITE_NAME +
      "/x/api/v1/" +
      suffix,
    headers: {
      Authorization: "Bearer " + runtime.jwt,
      "X-HAXCMS-Site-Token": await getSiteToken(),
      "Content-Type": "application/json",
    },
    data: body,
    validateStatus: () => true,
  });
}

// haxcms-site-editor-ui, wherever the theme put it, through shadow roots
const FIND_UI = `
function findUi() {
  function walk(root) {
    if (!root) { return null }
    var hit = root.querySelector('haxcms-site-editor-ui')
    if (hit) { return hit }
    var all = root.querySelectorAll('*')
    for (var i = 0; i < all.length; i++) {
      if (all[i].shadowRoot) {
        var r = walk(all[i].shadowRoot)
        if (r) { return r }
      }
    }
    return null
  }
  return walk(document)
}
`;

test(
  "the page check opens a finding from view mode on the first click",
  { timeout: 300000 },
  async (t) => {
    await loginViaUI(page, collector, runtime.baseUrl);
    await createSiteViaUI(page, collector, FIXED_SITE_NAME);
    relocateCreatedSite(runtime, FIXED_SITE_NAME);

    const created = await siteApi("POST", "items", {
      site: { name: EXPECTED_SITE_NAME },
      items: [Object.assign({ parent: null, order: 90, indent: 0 }, LONG_PAGE)],
    });
    assert.strictEqual(created.status, 200, "the long page was added");

    const url =
      runtime.baseUrl +
      "/" +
      SITE_URL_DIR +
      "/" +
      EXPECTED_SITE_NAME +
      "/" +
      LONG_PAGE.slug;
    try {
      await page.goto(url, { waitUntil: "networkidle2", timeout: 30000 });
    } catch {
      t.diagnostic("[e2e] networkidle2 timed out, retrying domcontentloaded");
      await page.goto(url, { waitUntil: "domcontentloaded", timeout: 30000 });
    }

    const hasUi = await waitFor(
      async () =>
        page.evaluate((src) => {
          eval(src);
          var ui = findUi();
          return !!(ui && ui.shadowRoot);
        }, FIND_UI),
      60000,
    );
    assert.ok(hasUi, "the editor top bar loaded");
    const hasCheck = await waitFor(
      async () =>
        page.evaluate((src) => {
          eval(src);
          var ui = findUi();
          return !!ui.shadowRoot.querySelector("#auditbutton");
        }, FIND_UI),
      15000,
    );
    if (!hasCheck) {
      t.skip(
        "this HAX build has no page check (#auditbutton); it ships after webcomponents PR #1662",
      );
      return;
    }

    // the badge says there is something to fix, while viewing
    const flagged = await waitFor(
      async () =>
        page.evaluate((src) => {
          eval(src);
          var ui = findUi();
          return (
            ui.editMode === false &&
            ui.auditStatus === "fix" &&
            (ui.auditFindings || []).some(function (f) {
              return f.kind === "alt";
            })
          );
        }, FIND_UI),
      30000,
    );
    assert.ok(flagged, "the page check flags the image's alt while viewing");

    // open the menu and click the image finding, once
    await page.evaluate((src) => {
      eval(src);
      findUi().auditMenuOpen = true;
    }, FIND_UI);
    const finding = await page.waitForFunction(
      (src) => {
        eval(src);
        var ui = findUi();
        var rows = ui.shadowRoot.querySelectorAll(
          "#auditmenu app-hax-user-menu-button.audit-finding",
        );
        for (var i = 0; i < rows.length; i++) {
          if (/alt/i.test(rows[i].getAttribute("label") || "")) {
            return rows[i];
          }
        }
        return null;
      },
      { timeout: 15000 },
      FIND_UI,
    );
    await finding.click();

    // one click: edit mode, the image active and on screen, Alt focused
    const landed = await waitFor(
      async () =>
        page.evaluate((src) => {
          eval(src);
          var ui = findUi();
          var store = globalThis.HaxStore
            ? globalThis.HaxStore.requestAvailability()
            : null;
          var node = store ? store.activeNode : null;
          if (!ui.editMode || !node || node.tagName !== "MEDIA-IMAGE") {
            return false;
          }
          var r = node.getBoundingClientRect();
          if (r.bottom < 0 || r.top > globalThis.innerHeight) {
            return false;
          }
          var a = document.activeElement;
          while (
            a &&
            a.tagName !== "SIMPLE-FIELDS-FIELD" &&
            a.shadowRoot &&
            a.shadowRoot.activeElement
          ) {
            a = a.shadowRoot.activeElement;
          }
          return !!(
            a &&
            a.tagName === "SIMPLE-FIELDS-FIELD" &&
            /(^|\.)alt$/.test(a.getAttribute("name") || "")
          );
        }, FIND_UI),
      30000,
    );
    if (!landed) {
      const state = await page.evaluate((src) => {
        eval(src);
        var ui = findUi();
        var store = globalThis.HaxStore
          ? globalThis.HaxStore.requestAvailability()
          : null;
        var node = store ? store.activeNode : null;
        var a = document.activeElement;
        while (a && a.shadowRoot && a.shadowRoot.activeElement) {
          a = a.shadowRoot.activeElement;
        }
        return {
          editMode: ui.editMode,
          active: node ? node.tagName : null,
          top: node ? Math.round(node.getBoundingClientRect().top) : null,
          focused: a ? a.tagName + ":" + (a.getAttribute("name") || "") : null,
        };
      }, FIND_UI);
      t.diagnostic("[e2e] after one click: " + JSON.stringify(state));
    }
    assert.ok(
      landed,
      "one click from view mode lands on the image's Alternative text field",
    );
  },
);
