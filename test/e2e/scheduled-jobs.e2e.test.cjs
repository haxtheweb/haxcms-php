// Same spec as haxcms-nodejs test/e2e/scheduled-jobs.e2e.test.cjs (keep the two in step;
// the backend differences live in helpers/flows.cjs).
"use strict";

// E2E test: the scheduled jobs of an install (haxtheweb/issues#3581), through
// the real APIs. A person turns Forms on for a site, sees its job in the list
// and runs it:
//   - a visitor gets neither the list nor a run
//   - the job is there right after the plugin is turned on, and has not run
//   - running it says it worked, and when it is next due
//   - turning the plugin off takes it out of the list
// The same file runs on haxcms-php (helpers/flows.cjs).

const test = require("node:test");
const assert = require("node:assert/strict");
const axios = require("axios");

const {
  setupE2ERuntime,
  teardownE2ERuntime,
  fetchSiteToken,
  createSiteViaApi,
  siteUrl,
} = require("./helpers");

const SITE = "e2escheduledjobs";
const JOB = "site/" + SITE + ":forms:prune";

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

function request(method, url, data, headers) {
  return axios({ method, url, data, headers, validateStatus: () => true });
}

async function schedules(method, suffix, data, visitor) {
  const headers = {};
  if (!visitor) {
    headers.Authorization = "Bearer " + runtime.jwt;
    const res = await request(
      "POST",
      runtime.baseUrl + "/system/api/v1/session/connection-test",
      {},
      headers,
    );
    headers["X-HAXCMS-User-Token"] = (res.data && res.data.userToken) || "";
  }
  return request(
    method,
    runtime.baseUrl + "/system/api/v1/configuration/schedules" + suffix,
    data,
    headers,
  );
}

async function plugin(id, action) {
  const res = await request(
    "POST",
    siteUrl(runtime, SITE) + "x/api/v1/plugins/" + id + "/" + action,
    {},
    {
      Authorization: "Bearer " + runtime.jwt,
      "X-HAXCMS-Site-Token": await fetchSiteToken(runtime, SITE),
    },
  );
  assert.strictEqual(res.status, 200, id + " " + JSON.stringify(res.data));
}

const jobIn = (res) => res.data.data.jobs.find((job) => job.key === JOB);

test(
  "a plugin's job is listed and runs when asked",
  { timeout: 180000 },
  async () => {
    await createSiteViaApi(runtime, SITE);
    await plugin("views", "enable");
    await plugin("forms", "enable");

    for (const [method, suffix] of [
      ["GET", ""],
      ["POST", "/run"],
    ]) {
      const visitor = await schedules(method, suffix, { job: JOB }, true);
      assert.ok([401, 403].includes(visitor.status), String(visitor.status));
      assert.ok(!JSON.stringify(visitor.data).includes("forms"));
    }

    const listed = await schedules("GET", "");
    assert.strictEqual(listed.status, 200, JSON.stringify(listed.data));
    assert.strictEqual(jobIn(listed).pluginTitle, "Forms");
    assert.strictEqual(jobIn(listed).last, null);
    assert.ok(jobIn(listed).next > Date.now());

    const none = await schedules("POST", "/run", { job: JOB + "x" });
    assert.strictEqual(none.status, 404, JSON.stringify(none.data));

    const ran = await schedules("POST", "/run", { job: JOB });
    assert.strictEqual(ran.status, 200, JSON.stringify(ran.data));
    assert.strictEqual(ran.data.data.outcome, "ran", JSON.stringify(ran.data));
    assert.strictEqual(jobIn(ran).ok, true);
    assert.ok(Math.abs(jobIn(ran).last - Date.now()) < 60000);

    await plugin("forms", "disable");
    const after = await schedules("GET", "");
    assert.strictEqual(jobIn(after), undefined);
  },
);
