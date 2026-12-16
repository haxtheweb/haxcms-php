// Same spec as haxcms-nodejs test/e2e/kit-questions.e2e.test.cjs (keep the two in step;
// the backend differences live in helpers/flows.cjs).
"use strict";

// E2E test: a Kit that asks questions (PRAW hax-testing runbook row C2;
// haxtheweb/issues#3434).
//
// No shipped Kit carries `choices` yet, so this test adds one to the install
// (_config/skeletons): a required text question filled into page titles and
// content, and a pages question that can leave a page out.
//
// Flow: boot isolated runtime (JWT auth ENABLED) -> write the Kit -> login ->
// open it with ?use-case=<name> -> the create dialog asks the Kit's questions
// -> type a site name and an answer with markup in it, untick one page ->
// Create. Expected, through the API: the answer is in the page title as text
// and HTML-escaped in the content, and the unticked page was not created.
//
// Constraints honored: CommonJS (.cjs), require(), globalThis (not window),
// node:test + node:assert/strict.

const test = require("node:test");
const assert = require("node:assert/strict");
const axios = require("axios");
const fs = require("fs-extra");
const path = require("path");

const {
  setupE2ERuntime,
  teardownE2ERuntime,
  launchBrowser,
  newPage,
  createResponseCollector,
  waitFor,
  waitForDeep,
  deepQuery,
  typeIntoShadow,
  selectors,
  findCreateSiteResponse,
  patchHaxcmsRootForHarness,
  relocateCreatedSite,
  loginViaUI,
  fetchSiteToken,
  siteUrl,
} = require("./helpers");

const KIT = "e2e-question-kit";
const SITE_NAME = "e2ekitquestions";
const ANSWER = "Hockey & <Friends>";

const SKELETON = {
  meta: {
    name: KIT,
    machineName: KIT,
    type: "skeleton",
    version: "1.0.0",
    useCaseTitle: "E2E Question Kit",
    useCaseDescription: "A Kit that asks questions, for the e2e suite.",
    category: ["Website"],
    tags: ["e2e"],
    attributes: [],
  },
  site: {
    name: KIT,
    description: "Welcome to {{choices.clubName}}",
    theme: "clean-one",
  },
  theme: { element: "clean-one", path: "@haxtheweb/clean-one/clean-one.js" },
  choices: [
    { id: "clubName", label: "Club name", type: "text", required: true },
    {
      id: "extras",
      label: "Extra pages",
      type: "pages",
      options: [{ value: "schedule", label: "Schedule" }],
      default: ["schedule"],
    },
  ],
  build: {
    type: "skeleton",
    structure: "from-skeleton",
    items: [
      {
        id: "home",
        title: "{{choices.clubName}} home",
        slug: "home",
        order: 0,
        parent: null,
        indent: 0,
        content: "<p>Welcome to {{choices.clubName}}.</p>",
        metadata: { published: true },
      },
      {
        id: "schedule",
        title: "Schedule",
        slug: "schedule",
        order: 1,
        parent: null,
        indent: 0,
        content: "<p>When we meet.</p>",
        metadata: { published: true },
      },
    ],
  },
};

let runtime = null;
let browser = null;
let page = null;
let collector = null;

test.before(
  async () => {
    runtime = await setupE2ERuntime();
    patchHaxcmsRootForHarness(runtime);
    const dir = path.join(runtime.runtimeConfigRoot, "skeletons");
    fs.ensureDirSync(dir);
    fs.writeJsonSync(path.join(dir, KIT + ".json"), SKELETON, { spaces: 2 });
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

const MODAL = selectors.create.siteCreationModalChain;

// The input of the Kit question field with this label, in the create dialog.
async function questionInput(label, type) {
  const modal = await deepQuery(page, MODAL);
  if (!modal) {
    return null;
  }
  const handle = await modal.evaluateHandle(
    (el, l, t) => {
      const fields = el.shadowRoot.querySelectorAll(
        ".kit-choices simple-fields-field",
      );
      for (const f of fields) {
        if (f.getAttribute("label") === l && f.shadowRoot) {
          const walk = (root) => {
            const hit = root.querySelector('input[type="' + t + '"]');
            if (hit) {
              return hit;
            }
            for (const e of root.querySelectorAll("*")) {
              if (e.shadowRoot) {
                const found = walk(e.shadowRoot);
                if (found) {
                  return found;
                }
              }
            }
            return null;
          };
          return walk(f.shadowRoot);
        }
      }
      return null;
    },
    label,
    type,
  );
  return handle.asElement();
}

test(
  "a Kit's questions fill the new site and leave out pages not picked",
  { timeout: 300000 },
  async (t) => {
    await loginViaUI(page, collector, runtime.baseUrl);
    const listed = await axios.get(
      runtime.baseUrl + "/system/api/v1/skeletons?includeDisabled=true",
      {
        headers: { Authorization: "Bearer " + runtime.jwt },
        validateStatus: () => true,
      },
    );
    assert.ok(
      JSON.stringify(listed.data).indexOf(KIT) !== -1,
      "the install lists the added Kit",
    );

    await page.goto(runtime.baseUrl + "/?use-case=" + KIT, {
      waitUntil: "domcontentloaded",
      timeout: 30000,
    });
    const asked = await waitFor(
      async () => questionInput("Club name", "text"),
      45000,
    );
    assert.ok(asked, "the create dialog asks the Kit's text question");

    // the dialog puts focus in the site name once it has opened (after
    // web-dialog's own open sequence, which focuses its first control a
    // frame earlier); start from there, as a person does
    const settledOnName = async () =>
      (await deepQuery(page, MODAL)).evaluate((m) => {
        const d = m.shadowRoot.querySelector("web-dialog");
        return (
          !!d &&
          d.tabIndex === 0 &&
          !!m.shadowRoot.activeElement &&
          m.shadowRoot.activeElement.id === "siteName"
        );
      });
    const focused = await waitFor(async () => {
      if (!(await settledOnName())) {
        return false;
      }
      // still there a moment later: no late focus is on its way
      await new Promise((r) => setTimeout(r, 300));
      return settledOnName();
    }, 15000);
    assert.ok(focused, "focus starts in the site name");
    await typeIntoShadow(page, selectors.create.siteNameInputChain, SITE_NAME);
    await asked.click();
    // a fast typist's pace
    await page.keyboard.type(ANSWER, { delay: 30 });
    const answered = await (
      await deepQuery(page, MODAL)
    ).evaluate((m) => m.choiceAnswers && m.choiceAnswers.clubName);
    if (answered !== ANSWER) {
      const state = await (
        await deepQuery(page, MODAL)
      ).evaluate((m) => ({
        siteName: m.siteName,
        answers: m.choiceAnswers,
        active: m.shadowRoot.activeElement
          ? m.shadowRoot.activeElement.id ||
            m.shadowRoot.activeElement.localName
          : null,
      }));
      t.diagnostic("[kit] dialog after typing " + JSON.stringify(state));
    }
    assert.strictEqual(
      answered,
      ANSWER,
      "the whole answer went into the question",
    );

    const extra = await questionInput("Schedule", "checkbox");
    assert.ok(extra, "the pages question lists the Schedule page");
    assert.ok(
      await extra.evaluate((i) => i.checked),
      "the Schedule page is picked by default",
    );
    // the native checkbox sits under simple-fields' own drawn box, so it
    // is activated the way a label click or the space bar does
    await extra.evaluate((i) => i.click());
    assert.ok(
      !(await extra.evaluate((i) => i.checked)),
      "the Schedule page is no longer picked",
    );

    const createBtn = await deepQuery(
      page,
      selectors.create.createSiteButtonChain,
    );
    assert.ok(createBtn, "the Create Site button is there");
    await createBtn.click();
    const created = await findCreateSiteResponse(collector, SITE_NAME, 60000);
    assert.ok(created, "the create request went out");
    assert.strictEqual(created.status, 200, "the site was created");
    relocateCreatedSite(runtime, SITE_NAME);

    // the site token from the API, as the editor gets it (both backends)
    const token = await fetchSiteToken(runtime, SITE_NAME);
    const api = (suffix) =>
      axios.get(siteUrl(runtime, SITE_NAME) + "x/api/v1/" + suffix, {
        headers: {
          Authorization: "Bearer " + runtime.jwt,
          "X-HAXCMS-Site-Token": token,
        },
        validateStatus: () => true,
      });
    const items = await api("items");
    assert.strictEqual(items.status, 200, "GET items on the new site");
    const list = items.data.data.items;
    const home = list.find((it) => it.slug === "home");
    assert.ok(home, "the home page was created");
    // titles are text: the answer is filled in and its markup is stripped
    assert.ok(
      home.title.indexOf("Hockey &") === 0 && /home$/.test(home.title),
      "the answer is in the page title (" + home.title + ")",
    );
    assert.ok(home.title.indexOf("<") === -1, "no markup reaches the title");
    assert.ok(
      !list.find((it) => it.slug === "schedule"),
      "the page that was not picked was not created",
    );
    const body = JSON.stringify((await api("content/home")).data);
    assert.ok(
      body.indexOf("Hockey &amp; &lt;Friends&gt;") !== -1,
      "the answer is HTML-escaped in the page content",
    );
    assert.ok(
      body.indexOf("<Friends>") === -1,
      "the answer never reaches the content as markup",
    );
    t.diagnostic("[kit] questions answered, page left out, answer escaped");
  },
);
