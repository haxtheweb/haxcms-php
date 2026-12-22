// Same spec as haxcms-nodejs test/e2e/page-drafts.e2e.test.cjs (keep the two in step;
// the backend differences live in helpers/flows.cjs).
"use strict";

// E2E test: unsaved page edits survive a reload and a save the API never got
// (PRAW hax-testing runbook rows D4 and D5; haxtheweb/issues#1306, #3508).
//
// Flow: boot isolated runtime (JWT auth ENABLED) -> login -> create
// HAXSITEAUTOMATEDTESTING -> add a page through the API, then:
//
//   D4  open it, Edit, type into the page and wait past the copy delay
//       (about 10 s after the last change). Reload WITHOUT saving, press Edit:
//       "Restore unsaved edits?" is asked; accept, the typed text is back;
//       Save, and the API has it.
//   D5  Edit, type again, then make the content save fail at the network
//       (as if the site API dropped). The edits are kept; with the network
//       back, a reload and Edit offer them again, and Save stores them.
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
  haxBodyEditModeActive,
  markerInHaxBody,
  clickEditorButtonById,
  acceptAdminConfirm,
  WALK_HAX_BODY_FN,
  fetchSiteToken,
  siteUrl,
} = require("./helpers");

const SITE = FIXED_SITE_NAME.toLowerCase();
const EDIT_SAVE = '[data-testid="haxcms-site-editor-ui-edit-save"]';
const PAGE = {
  title: "Draft page",
  slug: "draft-page",
  content: "<p>The saved text of the draft page.</p>",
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
    // a reload with unsaved edits may ask before leaving; leave
    page.on("dialog", async (dialog) => {
      try {
        await dialog.accept();
      } catch {
        /* ignore */
      }
    });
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

async function savedText() {
  const res = await siteApi("GET", "content/" + PAGE.slug);
  return res.status === 200 ? JSON.stringify(res.data) : "";
}

const PAGE_URL = () => siteUrl(runtime, SITE) + PAGE.slug;

async function openPage() {
  try {
    await page.goto(PAGE_URL(), { waitUntil: "networkidle2", timeout: 30000 });
  } catch {
    await page.goto(PAGE_URL(), {
      waitUntil: "domcontentloaded",
      timeout: 30000,
    });
  }
  const ready = await waitFor(
    async () =>
      page.evaluate((sel) => {
        const ui = document.querySelector("haxcms-site-editor-ui");
        const b = ui && ui.shadowRoot && ui.shadowRoot.querySelector(sel);
        return !!(
          b &&
          !b.hasAttribute("disabled") &&
          !b.hasAttribute("hidden")
        );
      }, EDIT_SAVE),
    45000,
  );
  assert.ok(ready, "the Edit button is ready");
}

// Press Edit and wait for hax-body to be editable with the page in it.
async function enterEdit() {
  const clicked = await clickEditorButtonById(page, EDIT_SAVE);
  assert.ok(clicked && clicked.clicked, "Edit pressed");
  const body = await waitFor(async () => {
    const s = await haxBodyEditModeActive(page);
    return s && s.found && s.editModeAttr ? s : null;
  }, 30000);
  assert.ok(body, "hax-body is in edit mode");
  await waitFor(async () => markerInHaxBody(page, "saved text"), 15000);
}

// Type at the end of the page's last paragraph with the real mouse and
// keyboard, so the editor's undo history counts it as a change.
async function typeAtEnd(text) {
  const handle = await page.evaluateHandle((walkSrc) => {
    eval(walkSrc);
    var body = walk(document);
    var ps = body ? body.querySelectorAll("p") : [];
    return ps.length ? ps[ps.length - 1] : null;
  }, WALK_HAX_BODY_FN);
  const p = handle.asElement();
  assert.ok(p, "the page has a paragraph to type into");
  // edit mode makes blocks editable a moment after the page is in hax-body;
  // a click before that leaves the keyboard on the page, so wait for it and
  // for the caret to really be in the paragraph
  const editable = await waitFor(
    async () => p.evaluate((el) => el.isContentEditable),
    15000,
  );
  assert.ok(editable, "the paragraph became editable");
  const inside = await waitFor(async () => {
    await p.click();
    return p.evaluate((el) => {
      const sel = el.getRootNode().getSelection
        ? el.getRootNode().getSelection()
        : globalThis.getSelection();
      return !!(sel && sel.anchorNode && el.contains(sel.anchorNode));
    });
  }, 15000);
  assert.ok(inside, "the caret is in the paragraph");
  await page.keyboard.press("End");
  await page.keyboard.type(text, { delay: 20 });
  const landed = await waitFor(
    async () => markerInHaxBody(page, text.trim()),
    5000,
  );
  if (!landed) {
    const state = await page.evaluate((walkSrc) => {
      eval(walkSrc);
      var body = walk(document);
      var a = document.activeElement;
      return {
        editMode: body && body.hasAttribute("edit-mode"),
        children: body ? body.children.length : -1,
        paragraphs: body
          ? Array.from(body.querySelectorAll("p")).map((x) => x.textContent)
          : [],
        active: a ? a.tagName : null,
        confirms: Array.from(
          document.querySelectorAll("haxcms-admin-confirm"),
        ).map((d) => d.title),
      };
    }, WALK_HAX_BODY_FN);
    process.stdout.write(
      "# [drafts] typing state " + JSON.stringify(state) + "\n",
    );
  }
  assert.ok(landed, 'typed "' + text.trim() + '" into the page');
}

// Press Save (Edit turns into Save in edit mode) and wait for its response.
async function pressSave() {
  const clicked = await clickEditorButtonById(page, EDIT_SAVE);
  assert.ok(clicked && clicked.clicked, "Save pressed");
}

// How many unsaved copies this browser keeps for the test site.
async function draftsKept() {
  return page.evaluate(async (siteName) => {
    const mod = await import(
      new URL(
        "build/es6/node_modules/@haxtheweb/haxcms-elements/lib/core/utils/HAXCMSPageDrafts.js",
        document.baseURI,
      ).href
    );
    const list = await mod.listSitePageDrafts(siteName);
    return Array.isArray(list) ? list.length : 0;
  }, SITE);
}

// Whether the editor is keeping this page's edits yet (it starts once the
// page has settled after Edit).
async function draftKeeperReady() {
  return waitFor(
    async () =>
      page.evaluate(async () => {
        const mod = await import(
          new URL(
            "build/es6/node_modules/@haxtheweb/haxcms-elements/lib/core/utils/HAXCMSPageDrafts.js",
            document.baseURI,
          ).href
        );
        return mod.pageDraftDiffers() !== null;
      }),
    20000,
  );
}

// Builds from webcomponents PR #1894 on keep edits from the first typed
// character; before that, typing in the seconds before the page settled was
// not kept when its save failed.
async function keepsEarlyTyping() {
  return page.evaluate(() => {
    const editor = customElements.get("haxcms-site-editor");
    return !!(editor && editor.prototype._watchEarlyTyping);
  });
}

async function restoreOffered() {
  const accepted = await acceptAdminConfirm(page, "restore unsaved", 20000);
  return accepted && accepted.accepted ? accepted : null;
}

test(
  "unsaved edits come back after a reload (D4)",
  { timeout: 300000 },
  async (t) => {
    await loginViaUI(page, collector, runtime.baseUrl);
    await createSiteViaUI(page, collector, FIXED_SITE_NAME);
    relocateCreatedSite(runtime, FIXED_SITE_NAME);
    const created = await siteApi("POST", "items", {
      site: { name: SITE },
      items: [Object.assign({ parent: null, order: 90, indent: 0 }, PAGE)],
    });
    assert.strictEqual(created.status, 200, "the page was added");

    // --- D4: reload without saving --------------------------------------
    const first = " Typed before a reload.";
    await openPage();
    await enterEdit();
    await typeAtEnd(first);
    // the copy is taken about 10 s after the last change
    await new Promise((r) => setTimeout(r, 12000));
    await openPage();
    assert.ok(
      (await savedText()).indexOf(first.trim()) === -1,
      "nothing was saved yet",
    );
    await enterEdit();
    const offered = await restoreOffered();
    assert.ok(offered, '"Restore unsaved edits?" was asked after the reload');
    assert.ok(
      await waitFor(async () => markerInHaxBody(page, first.trim()), 10000),
      "the typed text is back on the page",
    );
    await pressSave();
    assert.ok(
      await waitFor(
        async () => (await savedText()).indexOf(first.trim()) !== -1,
        30000,
      ),
      "Save stored the restored edits",
    );
    assert.ok(
      await waitFor(async () => (await draftsKept()) === 0, 15000),
      "a successful save drops the unsaved copy",
    );

    t.diagnostic("[drafts] reload recovery held");
  },
);

test(
  "unsaved edits survive a save the API never got (D5)",
  { timeout: 300000 },
  async (t) => {
    // --- D5: the save never reaches the API -----------------------------
    // A save pressed right after typing used to keep no copy, so a save that
    // never landed lost the edits (webcomponents PR #1823). Builds before
    // that flush the copy only through the undo history's watcher.
    const forcedFlush = await page.evaluate(async () => {
      const mod = await import(
        new URL(
          "build/es6/node_modules/@haxtheweb/haxcms-elements/lib/core/utils/HAXCMSPageDrafts.js",
          document.baseURI,
        ).href
      );
      return String(mod.flushPageDraft).indexOf("watcher.flush") === -1;
    });
    if (!forcedFlush) {
      t.skip(
        "this HAX build keeps no copy for a save pressed right after typing; D5 runs once the build has webcomponents PR #1823",
      );
      return;
    }
    const second = " Typed while the API was down.";
    await waitFor(async () => {
      const s = await haxBodyEditModeActive(page);
      return s && s.found && !s.editModeAttr;
    }, 20000);
    await openPage();
    await enterEdit();
    // with the fix, type at once: that is the case that lost edits
    if (!(await keepsEarlyTyping())) {
      assert.ok(await draftKeeperReady(), "the page's edits are being kept");
    }
    await typeAtEnd(second);
    await page.setRequestInterception(true);
    const drop = (req) => {
      if (
        req.method() === "PATCH" &&
        req.url().indexOf("/x/api/v1/content/") !== -1
      ) {
        req.abort("connectionfailed");
      } else {
        req.continue();
      }
    };
    page.on("request", drop);
    await pressSave();
    // the editor tries again before it gives up and keeps the edits
    await new Promise((r) => setTimeout(r, 15000));
    page.off("request", drop);
    await page.setRequestInterception(false);
    assert.ok(
      (await savedText()).indexOf(second.trim()) === -1,
      "the dropped save stored nothing",
    );
    const kept = await page.evaluate(async (siteName) => {
      const mod = await import(
        new URL(
          "build/es6/node_modules/@haxtheweb/haxcms-elements/lib/core/utils/HAXCMSPageDrafts.js",
          document.baseURI,
        ).href
      );
      const list = await mod.listSitePageDrafts(siteName);
      return (list || []).map(
        (d) => String(d.value || "").indexOf("API was down") !== -1,
      );
    }, SITE);
    process.stdout.write(
      "# [drafts] kept after the dropped save " + JSON.stringify(kept) + "\n",
    );
    assert.ok(
      kept.indexOf(true) !== -1,
      "the edits from the dropped save are kept in this browser",
    );
    await openPage();
    await enterEdit();
    assert.ok(
      await restoreOffered(),
      "the edits from the dropped save are offered after reconnecting",
    );
    assert.ok(
      await waitFor(async () => markerInHaxBody(page, second.trim()), 10000),
      "the edits from the dropped save are back on the page",
    );
    await pressSave();
    assert.ok(
      await waitFor(
        async () => (await savedText()).indexOf(second.trim()) !== -1,
        30000,
      ),
      "Save stored them once the API was back",
    );
    t.diagnostic("[drafts] dropped-save recovery held");
  },
);
