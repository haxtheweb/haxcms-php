// Same spec as haxcms-nodejs test/e2e/page-recovery.e2e.test.cjs (keep the two in step;
// the backend differences live in helpers/flows.cjs).
"use strict";

// E2E test: getting a page back, and keeping a locked one safe
// (PRAW hax-testing runbook rows E5, E6 and F5; haxtheweb/issues#3508).
//
// Flow: boot isolated runtime (JWT auth ENABLED) -> login -> create
// HAXSITEAUTOMATEDTESTING -> add a page through the API, then:
//
//   F5  save a second version of its content, open Page history
//       (?admin=revisions), pick the older content version, press "Restore
//       this version" and confirm. The page's content is the older version
//       again and the history has one more version, so nothing was lost.
//   E6  lock the page. A content save is refused (423) and leaves the file as
//       it was; moving the page still works (a lock protects only content and
//       title).
//   E5  unlock and delete the page. It lands in the site's trash; open Trash
//       (?admin=structure-trash) and press "Restore <title>". The page is back
//       in the outline with its content.
//
// Each step checks the data through the API, not only the screen.
//
// Constraints honored: CommonJS (.cjs), require(), globalThis (not window),
// node:test + node:assert/strict.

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
  clickByRole,
  fetchSiteToken,
  siteUrl,
} = require("./helpers");

const SITE = FIXED_SITE_NAME.toLowerCase();

const PAGE = {
  title: "Recovery page",
  slug: "recovery-page",
  content: "<p>First version of the recovery page.</p>",
};
const SECOND = "<p>Second version of the recovery page.</p>";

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
async function siteToken() {
  if (!cachedSiteToken) {
    cachedSiteToken = await fetchSiteToken(runtime, SITE);
  }
  return cachedSiteToken;
}

async function siteApi(method, suffix, body) {
  // first: asking for the token can renew runtime.jwt
  const token = await siteToken();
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

async function items() {
  const res = await siteApi("GET", "items");
  assert.strictEqual(res.status, 200, "GET items");
  return res.data.data.items;
}

async function content(idOrSlug) {
  const res = await siteApi("GET", "content/" + idOrSlug);
  return res.status === 200 ? JSON.stringify(res.data) : "";
}

async function openAdmin(slug, route) {
  const url = siteUrl(runtime, SITE) + slug + "?admin=" + route;
  try {
    await page.goto(url, { waitUntil: "networkidle2", timeout: 30000 });
  } catch {
    await page.goto(url, { waitUntil: "domcontentloaded", timeout: 30000 });
  }
}

// The first element matching `selector` anywhere, through open shadow roots.
async function deep(selector) {
  const handle = await page.evaluateHandle((sel) => {
    const walk = (root) => {
      const hit = root.querySelector(sel);
      if (hit) {
        return hit;
      }
      const all = root.querySelectorAll("*");
      for (let i = 0; i < all.length; i++) {
        if (all[i].shadowRoot) {
          const found = walk(all[i].shadowRoot);
          if (found) {
            return found;
          }
        }
      }
      return null;
    };
    return walk(document);
  }, selector);
  const el = handle.asElement();
  if (!el) {
    await handle.dispose();
  }
  return el;
}

test(
  "a page can be restored from history and from the trash, and a lock keeps its content",
  { timeout: 420000 },
  async (t) => {
    await loginViaUI(page, collector, runtime.baseUrl);
    await createSiteViaUI(page, collector, FIXED_SITE_NAME);
    relocateCreatedSite(runtime, FIXED_SITE_NAME);

    const created = await siteApi("POST", "items", {
      site: { name: SITE },
      items: [Object.assign({ parent: null, order: 90, indent: 0 }, PAGE)],
    });
    assert.strictEqual(created.status, 200, "the page was added");
    const added = (await items()).find((it) => it.slug === PAGE.slug);
    assert.ok(added, "the page is in the outline");
    const id = added.id;

    // --- F5: restore an older version from Page history -----------------
    const saved = await siteApi("PATCH", "content/" + id, {
      body: '<page-break title="' + PAGE.title + '"></page-break>' + SECOND,
    });
    assert.strictEqual(saved.status, 200, "the second version saved");
    assert.ok(
      (await content(id)).indexOf("Second version") !== -1,
      "the page holds the second version",
    );
    const before = await siteApi("GET", "items/" + id + "/revisions");
    assert.strictEqual(before.status, 200, "GET revisions");
    const countBefore = before.data.data.revisions
      ? before.data.data.revisions.length
      : before.data.data.length;

    await openAdmin(PAGE.slug, "revisions");
    const rows = await waitFor(
      async () =>
        page.evaluate(() => {
          const walk = (root) => {
            const d = root.querySelector("haxcms-page-revisions-dialog");
            if (d) {
              return d;
            }
            const all = root.querySelectorAll("*");
            for (let i = 0; i < all.length; i++) {
              if (all[i].shadowRoot) {
                const f = walk(all[i].shadowRoot);
                if (f) {
                  return f;
                }
              }
            }
            return null;
          };
          const d = walk(document);
          if (!d || !d.shadowRoot) {
            return 0;
          }
          return d.shadowRoot.querySelectorAll(
            '[data-testid="haxcms-page-revisions-dialog-row"][data-kind="content"], button.rev[data-kind="content"]',
          ).length;
        }),
      45000,
    );
    assert.ok(
      rows >= 2,
      "Page history lists at least two content versions (" + rows + ")",
    );
    // the newest content row is the current version; the next one is older
    const older = await page.evaluateHandle(() => {
      const walk = (root) => {
        const d = root.querySelector("haxcms-page-revisions-dialog");
        if (d) {
          return d;
        }
        const all = root.querySelectorAll("*");
        for (let i = 0; i < all.length; i++) {
          if (all[i].shadowRoot) {
            const f = walk(all[i].shadowRoot);
            if (f) {
              return f;
            }
          }
        }
        return null;
      };
      return walk(document).shadowRoot.querySelectorAll(
        '[data-testid="haxcms-page-revisions-dialog-row"][data-kind="content"], button.rev[data-kind="content"]',
      )[1];
    });
    await older.asElement().click();
    const restoreBtn = await waitFor(
      async () => deep("button.restore-btn:not([disabled])"),
      15000,
    );
    assert.ok(restoreBtn, "the older version offers Restore this version");
    await restoreBtn.click();
    const confirmBtn = await waitFor(
      async () =>
        deep(
          '[data-testid="haxcms-page-revisions-dialog-confirm-restore"]:not([disabled]), button.confirm-restore:not([disabled])',
        ),
      15000,
    );
    assert.ok(confirmBtn, "the restore asks to confirm");
    // the confirm button shares its name with the button that opened it, so
    // it is found by its test ID (its class until the build has the ID)
    await confirmBtn.click();
    const outcome = await waitFor(
      async () =>
        page.evaluate(() => {
          const walk = (root) => {
            const d = root.querySelector("haxcms-page-revisions-dialog");
            if (d) {
              return d;
            }
            const all = root.querySelectorAll("*");
            for (let i = 0; i < all.length; i++) {
              if (all[i].shadowRoot) {
                const f = walk(all[i].shadowRoot);
                if (f) {
                  return f;
                }
              }
            }
            return null;
          };
          const d = walk(document);
          return d && !d.restoring ? { error: d._error || "" } : null;
        }),
      30000,
    );
    t.diagnostic("[recovery] restore finished: " + JSON.stringify(outcome));
    const restored = await waitFor(
      async () => (await content(id)).indexOf("First version") !== -1,
      30000,
    );
    assert.ok(restored, "the page holds the first version again");
    const after = await siteApi("GET", "items/" + id + "/revisions");
    const countAfter = after.data.data.revisions
      ? after.data.data.revisions.length
      : after.data.data.length;
    assert.ok(
      countAfter > countBefore,
      "the restore was added as a new version (" +
        countBefore +
        " -> " +
        countAfter +
        "), so nothing was lost",
    );

    // --- E6: a locked page keeps its content and can still move ---------
    const locked = await siteApi("PATCH", "items/" + id, {
      site: { name: SITE },
      operation: "setLocked",
      locked: true,
    });
    assert.strictEqual(locked.status, 200, "the page was locked");
    const refused = await siteApi("PATCH", "content/" + id, {
      body:
        '<page-break title="' +
        PAGE.title +
        '"></page-break><p>Edit while locked.</p>',
    });
    assert.strictEqual(refused.status, 423, "a content save is refused (423)");
    assert.ok(
      (await content(id)).indexOf("Edit while locked") === -1,
      "the locked page's content did not change",
    );
    const moved = await siteApi("PATCH", "items/" + id, {
      site: { name: SITE },
      operation: "moveUp",
    });
    assert.strictEqual(moved.status, 200, "a locked page can still move");
    await siteApi("PATCH", "items/" + id, {
      site: { name: SITE },
      operation: "setLocked",
      locked: false,
    });

    // --- E5: delete, then restore from Trash ----------------------------
    const deleted = await siteApi("DELETE", "items/" + id, {
      site: { name: SITE },
    });
    assert.strictEqual(deleted.status, 200, "the page was deleted");
    assert.ok(
      !(await items()).find((it) => it.id === id),
      "the page left the outline",
    );
    const trash = await siteApi("GET", "trash");
    assert.strictEqual(trash.status, 200, "GET trash");
    assert.ok(
      JSON.stringify(trash.data).indexOf(PAGE.title) !== -1,
      "the page is in the trash",
    );

    const home = (await items()).find((it) => !it.parent);
    await openAdmin(home.slug, "structure-trash");
    const restoreFromTrash = await waitFor(async () => {
      try {
        await clickByRole(page, "button", "Restore " + PAGE.title, null);
        return true;
      } catch {
        return false;
      }
    }, 45000);
    assert.ok(restoreFromTrash, 'Trash offers "Restore ' + PAGE.title + '"');
    const back = await waitFor(
      async () => (await items()).find((it) => it.title === PAGE.title),
      30000,
    );
    assert.ok(back, "the page is back in the outline");
    assert.ok(
      (await content(back.id)).indexOf("First version") !== -1,
      "the restored page has its content",
    );
    t.diagnostic("[recovery] history restore, lock and trash restore all held");
  },
);
