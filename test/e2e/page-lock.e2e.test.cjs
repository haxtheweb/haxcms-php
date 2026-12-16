// Same spec as haxcms-nodejs test/e2e/page-lock.e2e.test.cjs (keep the two in step;
// the backend differences live in helpers/flows.cjs).
"use strict";

// E2E test: a locked page in the editor (PRAW hax-testing runbook row E6;
// haxtheweb/issues#3520). page-recovery checks the lock through the API (a
// content save is refused, a move is not); this checks what an author sees:
//   1. a page locked through the API opens with Edit disabled and an
//      "Unlock page" button in its place
//   2. clicking Edit anyway does not start editing
//   3. clicking Unlock page (a real mouse click) unlocks it: the API reports
//      it unlocked and Edit starts editing again
// The same file runs on haxcms-php; helpers/flows.cjs holds the differences.

const test = require("node:test");
const assert = require("node:assert/strict");
const axios = require("axios");

const {
  setupE2ERuntime,
  teardownE2ERuntime,
  launchBrowser,
  newPage,
  createResponseCollector,
  waitFor,
  loginViaUI,
  createSiteViaApi,
  fetchSiteToken,
  siteUrl,
  haxBodyEditModeActive,
  waitForViewTransitions,
} = require("./helpers");

const SITE = "e2epagelock";
const PAGE = { title: "Locked page", slug: "locked-page" };

let runtime = null;
let browser = null;
let page = null;
let collector = null;

test.before(
  async () => {
    runtime = await setupE2ERuntime();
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

async function siteApi(method, suffix, body) {
  // first: asking for the token can renew runtime.jwt
  const token = await fetchSiteToken(runtime, SITE);
  return axios({
    method,
    url: siteUrl(runtime, SITE) + "x/api/v1/" + suffix,
    headers: {
      Authorization: "Bearer " + runtime.jwt,
      "X-HAXCMS-Site-Token": token,
      "Content-Type": "application/json",
    },
    data: body,
    validateStatus: () => true,
  });
}

async function pageItem() {
  const res = await siteApi("GET", "items");
  assert.strictEqual(res.status, 200, "GET items");
  return res.data.data.items.find((item) => item.slug === PAGE.slug);
}

// the top bar buttons, as the author sees them
async function topBar() {
  return page.evaluate(() => {
    const ui = document.querySelector("haxcms-site-editor-ui");
    const root = ui && ui.shadowRoot;
    const state = (id) => {
      const el = root && root.querySelector(id);
      if (!el) return null;
      return {
        disabled: el.hasAttribute("disabled"),
        hidden: el.hasAttribute("hidden"),
        label: el.getAttribute("label") || "",
      };
    };
    return { edit: state("#editbutton"), lock: state("#lockbutton") };
  });
}

test(
  "a locked page can't be edited until it is unlocked (E6)",
  { timeout: 300000 },
  async (t) => {
    await loginViaUI(page, collector, runtime.baseUrl);
    const created = await createSiteViaApi(runtime, SITE);
    assert.strictEqual(created.status, 200, "the site was created");
    const added = await siteApi("POST", "items", {
      site: { name: SITE },
      items: [
        {
          id: "item-locked-page",
          title: PAGE.title,
          slug: PAGE.slug,
          parent: null,
          indent: 0,
          order: 90,
          content: "<p>Locked content.</p>",
        },
      ],
    });
    assert.strictEqual(added.status, 200, "the page was added");
    const item = await pageItem();
    assert.ok(item, "the page is in the outline");
    const locked = await siteApi("PATCH", "items/" + item.id, {
      site: { name: SITE },
      operation: "setLocked",
      locked: true,
    });
    assert.strictEqual(locked.status, 200, "the page was locked");

    // 1. Edit disabled, Unlock page in its place
    const url = siteUrl(runtime, SITE) + PAGE.slug;
    try {
      await page.goto(url, { waitUntil: "networkidle2", timeout: 30000 });
    } catch {
      await page.goto(url, { waitUntil: "domcontentloaded", timeout: 30000 });
    }
    const lockedBar = await waitFor(async () => {
      const bar = await topBar();
      return bar.edit && bar.lock && bar.edit.disabled && !bar.lock.hidden
        ? bar
        : null;
    }, 45000);
    assert.ok(
      lockedBar,
      "Edit is disabled and Unlock page shows on a locked page",
    );
    t.diagnostic("[lock] locked top bar " + JSON.stringify(lockedBar));

    // 2. Edit, pressed anyway, does not start editing
    await waitForViewTransitions(page);
    const editHandle = await page.$("haxcms-site-editor-ui >>> #editbutton");
    assert.ok(editHandle, "the Edit button is there");
    await editHandle.click().catch(() => {});
    const editing = await haxBodyEditModeActive(page);
    assert.ok(
      !(editing && editing.found && editing.editModeAttr),
      "a locked page does not go into edit mode",
    );

    // 3. Unlock page with the mouse; Edit works again
    await waitForViewTransitions(page);
    const lockHandle = await page.$("haxcms-site-editor-ui >>> #lockbutton");
    assert.ok(lockHandle, "the Unlock page button is there");
    await lockHandle.click();
    const unlocked = await waitFor(async () => {
      const current = await pageItem();
      return current && !(current.metadata && current.metadata.locked)
        ? current
        : null;
    }, 20000);
    assert.ok(unlocked, "the API reports the page unlocked");
    const openBar = await waitFor(async () => {
      const bar = await topBar();
      return bar.edit && !bar.edit.disabled && bar.lock && bar.lock.hidden
        ? bar
        : null;
    }, 20000);
    assert.ok(openBar, "Edit is enabled again and Unlock page is gone");
    // unlocking re-renders the page with a view transition, which takes
    // clicks while it plays
    await waitForViewTransitions(page);
    const editAgain = await page.$("haxcms-site-editor-ui >>> #editbutton");
    await editAgain.click();
    const nowEditing = await waitFor(async () => {
      const s = await haxBodyEditModeActive(page);
      return s && s.found && s.editModeAttr ? s : null;
    }, 30000);
    assert.ok(nowEditing, "the unlocked page goes into edit mode");
  },
);
