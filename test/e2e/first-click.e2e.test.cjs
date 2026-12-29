// Same spec as haxcms-nodejs test/e2e/first-click.e2e.test.cjs (keep the two in step;
// the backend differences live in helpers/flows.cjs).
"use strict";

// E2E test: the first click on Save or Cancel counts, right after typing
// (haxtheweb/issues#3542 A2 and K3, carried to haxtheweb/issues#3546).
//
// A runbook pass saw the first click on Save or Cancel swallowed after typing
// in a paragraph: the block toolbar showed instead, and a second click worked.
// The other specs press those buttons with element.click(), which skips the
// pointer events a person sends, so they could not catch it. This spec types
// with the real keyboard and then presses each button ONCE with the real
// mouse (move, down, up), at desktop width and at a phone width:
//
//   Save    one press sends the content save and leaves edit mode.
//   Cancel  one press leaves edit mode, or asks "Discard unsaved changes?"
//           (then Discard leaves it); nothing is saved.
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
  WALK_HAX_BODY_FN,
  fetchSiteToken,
  siteUrl,
} = require("./helpers");

const SITE = FIXED_SITE_NAME.toLowerCase();
const EDIT_SAVE = '[data-testid="haxcms-site-editor-ui-edit-save"]';
const CANCEL = '[data-testid="haxcms-site-editor-ui-cancel"]';
const PAGE = {
  title: "First click page",
  slug: "first-click-page",
  content:
    "<p>The saved text of the first click page.</p><p>A second paragraph to type into.</p>",
};
const WIDTHS = [
  { width: 1280, height: 900 },
  { width: 390, height: 800 },
];

let runtime = null;
let browser = null;
let page = null;
let collector = null;
let contentSaves = 0;

test.before(
  async () => {
    runtime = await setupE2ERuntime();
    patchHaxcmsRootForHarness(runtime);
    browser = await launchBrowser();
    page = await newPage(browser);
    collector = createResponseCollector(page);
    page.on("request", (req) => {
      if (
        req.method() === "PATCH" &&
        req.url().indexOf("/x/api/v1/content/") !== -1
      ) {
        contentSaves++;
      }
    });
    // leaving with unsaved edits may ask; leave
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

async function savedText() {
  const res = await siteApi("GET", "content/" + PAGE.slug);
  return res.status === 200 ? JSON.stringify(res.data) : "";
}

async function editMode() {
  const s = await haxBodyEditModeActive(page);
  return !!(s && s.found && s.editModeAttr);
}

// Where a top-bar button is, and whether it can be pressed.
async function buttonBox(sel) {
  return page.evaluate((s) => {
    const ui = document.querySelector("haxcms-site-editor-ui");
    const b = ui && ui.shadowRoot && ui.shadowRoot.querySelector(s);
    if (!b || b.hasAttribute("disabled") || b.hasAttribute("hidden")) {
      return null;
    }
    const r = b.getBoundingClientRect();
    if (!r.width || !r.height) {
      return null;
    }
    return { x: r.x + r.width / 2, y: r.y + r.height / 2 };
  }, sel);
}

// One press with the real mouse, the way a person does it.
async function pressOnce(sel, name) {
  const box = await waitFor(async () => buttonBox(sel), 30000);
  assert.ok(box, name + " is on screen");
  await page.mouse.move(box.x, box.y, { steps: 8 });
  await page.mouse.down();
  await new Promise((r) => setTimeout(r, 80));
  await page.mouse.up();
}

async function openPage() {
  const url = siteUrl(runtime, SITE) + PAGE.slug;
  try {
    await page.goto(url, { waitUntil: "networkidle2", timeout: 30000 });
  } catch {
    await page.goto(url, { waitUntil: "domcontentloaded", timeout: 30000 });
  }
  assert.ok(
    await waitFor(async () => buttonBox(EDIT_SAVE), 45000),
    "the Edit button is ready",
  );
}

// Edit is pressed the way the other specs press it; this spec is about the
// press that follows typing.
async function enterEdit() {
  assert.ok(
    await waitFor(async () => buttonBox(EDIT_SAVE), 30000),
    "Edit is on screen",
  );
  const clicked = await clickEditorButtonById(page, EDIT_SAVE);
  assert.ok(clicked && clicked.clicked, "Edit pressed");
  assert.ok(await waitFor(editMode, 30000), "hax-body is in edit mode");
  await waitFor(async () => markerInHaxBody(page, "saved text"), 15000);
}

// The page's last paragraph. Found again on every use: the editor can swap
// its content in a moment after edit mode starts.
async function lastParagraph() {
  const handle = await page.evaluateHandle((walkSrc) => {
    eval(walkSrc);
    var body = walk(document);
    var ps = body ? body.querySelectorAll("p") : [];
    return ps.length ? ps[ps.length - 1] : null;
  }, WALK_HAX_BODY_FN);
  return handle.asElement();
}

// Click into the last paragraph and type at its end with the real keyboard.
async function typeAtEnd(text) {
  // what the last try saw, so a failure says why (haxtheweb/issues#3593 X4:
  // this step fails now and then, and "the caret is not there" alone does
  // not say whether the paragraph was missing, not yet editable, or covered)
  let seen = "no paragraph found";
  const inside = await waitFor(async () => {
    try {
      const p = await lastParagraph();
      if (!p) {
        seen = "no paragraph found";
        return false;
      }
      if (!(await p.evaluate((el) => el.isContentEditable))) {
        seen = "the last paragraph is not editable yet";
        return false;
      }
      await p.click();
      const at = await p.evaluate((el) => {
        const sel = el.getRootNode().getSelection
          ? el.getRootNode().getSelection()
          : globalThis.getSelection();
        if (sel && sel.anchorNode && el.contains(sel.anchorNode)) {
          return "";
        }
        // what a click on the paragraph's centre reaches instead of it
        const r = el.getBoundingClientRect();
        let root = document;
        let hit = null;
        for (let i = 0; i < 12; i++) {
          const next = root.elementFromPoint(
            r.x + r.width / 2,
            r.y + r.height / 2,
          );
          if (!next || next === hit) {
            break;
          }
          hit = next;
          if (!next.shadowRoot) {
            break;
          }
          root = next.shadowRoot;
        }
        return (
          "the caret is not in the paragraph; a click on its centre (y=" +
          Math.round(r.y + r.height / 2) +
          " of " +
          globalThis.innerHeight +
          ") reaches <" +
          (hit ? hit.localName : "nothing") +
          ">"
        );
      });
      seen = at;
      return at === "";
    } catch {
      // the paragraph was replaced while we clicked; find it again
      seen = "the paragraph was replaced during the click";
      return false;
    }
  }, 20000);
  assert.ok(inside, "the caret is in an editable paragraph (" + seen + ")");
  await page.keyboard.press("End");
  await page.keyboard.type(text, { delay: 20 });
  assert.ok(
    await waitFor(async () => markerInHaxBody(page, text.trim()), 5000),
    'typed "' + text.trim() + '" into the page',
  );
}

// The "Discard unsaved changes?" question, found through shadow roots; it
// returns the Discard button once the question is showing.
async function discardButton() {
  const handle = await page.evaluateHandle(() => {
    // only once it has settled where a person would press it: the element
    // under its centre is the button (the dialog animates in)
    const onTop = (b) => {
      const r = b.getBoundingClientRect();
      if (!r.width || !r.height) {
        return false;
      }
      let root = document;
      let hit = null;
      for (let i = 0; i < 10; i++) {
        hit = root.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2);
        if (!hit || !hit.shadowRoot || hit.shadowRoot === root) {
          break;
        }
        root = hit.shadowRoot;
      }
      return !!hit && (hit === b || b.contains(hit));
    };
    let found = null;
    const walk = (root) => {
      if (!root || found) {
        return;
      }
      root.querySelectorAll("button, simple-toolbar-button").forEach((b) => {
        if (
          !found &&
          /discard changes/i.test(
            b.textContent || b.getAttribute("label") || "",
          ) &&
          onTop(b)
        ) {
          found = b;
        }
      });
      root.querySelectorAll("*").forEach((n) => {
        if (n.shadowRoot) {
          walk(n.shadowRoot);
        }
      });
    };
    walk(document);
    return found;
  });
  return handle.asElement();
}

test(
  "one click on Save or Cancel right after typing counts (A2)",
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

    for (const vp of WIDTHS) {
      await page.setViewport(vp);
      const at = " at " + vp.width + "px";

      // --- Save: one press saves and leaves edit mode -------------------
      const typed = " Saved with one click " + vp.width + ".";
      await openPage();
      await enterEdit();
      await typeAtEnd(typed);
      const savesBefore = contentSaves;
      await pressOnce(EDIT_SAVE, "Save");
      assert.ok(
        await waitFor(async () => contentSaves > savesBefore, 10000),
        "one press on Save sent the save" + at,
      );
      assert.ok(
        await waitFor(async () => !(await editMode()), 15000),
        "one press on Save left edit mode" + at,
      );
      assert.ok(
        await waitFor(
          async () => (await savedText()).indexOf(typed.trim()) !== -1,
          20000,
        ),
        "the typed text was stored" + at,
      );

      // --- Cancel: one press leaves or asks -----------------------------
      const dropped = " Thrown away with one click " + vp.width + ".";
      await enterEdit();
      await typeAtEnd(dropped);
      const savesBeforeCancel = contentSaves;
      await pressOnce(CANCEL, "Cancel");
      const answered = await waitFor(
        async () => !(await editMode()) || !!(await discardButton()),
        10000,
      );
      assert.ok(
        answered,
        "one press on Cancel left edit mode or asked to discard" + at,
      );
      const discard = await discardButton();
      if (discard) {
        // one press with the real mouse on Discard changes, too
        const r = await discard.evaluate((b) => {
          const box = b.getBoundingClientRect();
          return { x: box.x + box.width / 2, y: box.y + box.height / 2 };
        });
        await page.mouse.move(r.x, r.y, { steps: 6 });
        await page.mouse.down();
        await new Promise((res) => setTimeout(res, 80));
        await page.mouse.up();
      }
      assert.ok(
        await waitFor(async () => !(await editMode()), 15000),
        "Cancel, then Discard changes, left edit mode" + at,
      );
      assert.strictEqual(
        contentSaves,
        savesBeforeCancel,
        "Cancel sent no save" + at,
      );
      t.diagnostic("[first-click] Save and Cancel held" + at);
    }
  },
);
