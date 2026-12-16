// Same spec as haxcms-nodejs test/e2e/outline-depth.e2e.test.cjs (keep the two in step;
// the backend differences live in helpers/flows.cjs).
"use strict";

// E2E test: the outline is never deeper than 10 levels (PRAW hax-testing
// runbook row E3; haxtheweb/issues#3466, #3520). Through the site API, the
// way the editor, imports and agents add pages:
//   1. ten levels of pages, added in one bulk create, are accepted
//   2. one page under the tenth level is refused (tooDeep)
//   3. a bulk create that would reach an eleventh level is refused whole,
//      and nothing of it is written (it used to slip past the cap)
//   4. an outline save that puts a page at the eleventh level is refused
// The same file runs on haxcms-php; helpers/flows.cjs holds the differences.

const test = require("node:test");
const assert = require("node:assert/strict");
const axios = require("axios");

const {
  setupE2ERuntime,
  teardownE2ERuntime,
  createSiteViaApi,
  fetchSiteToken,
  siteUrl,
} = require("./helpers");

const SITE = "e2eoutlinedepth";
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

async function itemIds() {
  const res = await siteApi("GET", "items");
  assert.strictEqual(res.status, 200, "GET items");
  return res.data.data.items.map((item) => item.id);
}

// a refusal for depth, whichever way the backend words the envelope
function refusedForDepth(res) {
  const data = res.data && (res.data.data || res.data);
  return (
    res.status === 400 &&
    !!data &&
    (data.reason === "tooDeep" || data.code === "OUTLINE_TOO_DEEP")
  );
}

test(
  "pages nest at most ten levels deep (E3)",
  { timeout: 120000 },
  async () => {
    const created = await createSiteViaApi(runtime, SITE);
    assert.strictEqual(created.status, 200, "the site was created");

    // 1. ten levels in one bulk create
    const chain = [];
    for (let level = 1; level <= 10; level++) {
      chain.push({
        id: "depth-" + level,
        title: "Level " + level,
        parent: level === 1 ? null : "depth-" + (level - 1),
        indent: level - 1,
        order: 0,
      });
    }
    const ten = await siteApi("POST", "items", {
      site: { name: SITE },
      items: chain,
    });
    assert.strictEqual(ten.status, 200, "ten levels are accepted");
    const afterTen = await itemIds();
    assert.ok(
      afterTen.includes("depth-10"),
      "the tenth level is in the outline",
    );

    // 2. one page under the tenth level
    const single = await siteApi("POST", "items", {
      site: { name: SITE },
      parent: "depth-10",
      node: { title: "Level eleven" },
    });
    assert.ok(refusedForDepth(single), "a page at level 11 is refused");

    // 3. a bulk create reaching level 11 is refused whole
    const bulk = await siteApi("POST", "items", {
      site: { name: SITE },
      items: [
        {
          id: "depth-side",
          title: "Beside",
          parent: "depth-9",
          indent: 9,
          order: 1,
        },
        {
          id: "depth-11",
          title: "Level eleven",
          parent: "depth-10",
          indent: 10,
          order: 0,
        },
      ],
    });
    assert.ok(
      refusedForDepth(bulk),
      "a bulk create reaching level 11 is refused",
    );
    const afterBulk = await itemIds();
    assert.ok(!afterBulk.includes("depth-11"), "no page was added at level 11");
    assert.ok(
      !afterBulk.includes("depth-side"),
      "the refused request added none of its pages",
    );
    assert.strictEqual(
      afterBulk.length,
      afterTen.length,
      "the outline is unchanged",
    );

    // 4. an outline save putting a page at level 11
    const current = (await siteApi("GET", "items")).data.data.items;
    const saved = await siteApi("PATCH", "site/outline", {
      site: { name: SITE },
      items: current.concat([
        {
          id: "depth-outline-11",
          title: "Level eleven",
          parent: "depth-10",
          indent: 10,
          order: 0,
          new: true,
        },
      ]),
    });
    assert.ok(
      refusedForDepth(saved),
      "an outline save reaching level 11 is refused",
    );
    assert.ok(
      !(await itemIds()).includes("depth-outline-11"),
      "the outline save wrote nothing",
    );
  },
);
