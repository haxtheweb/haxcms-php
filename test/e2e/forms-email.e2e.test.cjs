// Same spec as haxcms-nodejs test/e2e/forms-email.e2e.test.cjs (keep the two in step;
// the backend differences live in helpers/flows.cjs).
"use strict";

// E2E test: a plugin sends mail (haxtheweb/issues#3579). A person sets the
// install's mail server, turns Forms on for a site and says who hears about
// submissions; a visitor sends the Contact form; the mail server gets one
// note. All through the real APIs and a real SMTP connection:
//   - the visitor is answered as if there were no mail
//   - the note names the form and links to this site on this install, and has
//     nothing of what the visitor sent
//   - while the mail server is away the note waits, the scheduled job says
//     why, and running it once the server is back sends the note
//   - with the address taken out, the next submission sends nothing
// The same file runs on haxcms-php (helpers/flows.cjs).

const test = require("node:test");
const assert = require("node:assert/strict");
const crypto = require("node:crypto");
const axios = require("axios");

const {
  setupE2ERuntime,
  teardownE2ERuntime,
  fetchSiteToken,
  createSiteViaApi,
  siteUrl,
  waitFor,
  TEST_MAIL,
} = require("./helpers");
const { startSmtpServer } = require("../_helpers/smtp-server.cjs");

const SITE = "e2eformsemail";
const CONTACT = "5c1f0a92-7d34-4b8e-a6c5-2e9b1d3f4a60";

let runtime = null;
let smtp = null;

test.before(
  async () => {
    smtp = await startSmtpServer({ host: TEST_MAIL.listen });
    runtime = await setupE2ERuntime();
  },
  { timeout: 120000 },
);

test.after(
  async () => {
    if (runtime) {
      try {
        // the PHP suite shares one install: leave it without a mail server
        await mailServer("DELETE");
        await teardownE2ERuntime(runtime);
      } catch {
        /* ignore */
      }
    }
    if (smtp) {
      smtp.close();
    }
  },
  { timeout: 60000 },
);

function request(method, url, data, headers) {
  return axios({ method, url, data, headers, validateStatus: () => true });
}

async function systemHeaders() {
  const res = await request(
    "POST",
    runtime.baseUrl + "/system/api/v1/session/connection-test",
    {},
    { Authorization: "Bearer " + runtime.jwt },
  );
  return {
    Authorization: "Bearer " + runtime.jwt,
    "X-HAXCMS-User-Token": (res.data && res.data.userToken) || "",
  };
}

// the mail settings, with the fresh sign-in check they ask for
async function mailServer(method, mailSettings) {
  const api = runtime.baseUrl + "/system/api/v1/";
  const headers = await systemHeaders();
  const check = await request(
    "POST",
    api + "session/reauthenticate",
    { scope: "system.mail", password: runtime.credentials.password },
    headers,
  );
  assert.strictEqual(check.status, 200, JSON.stringify(check.data));
  headers["X-HAXCMS-Reauthentication"] = check.data.data.nonce;
  return request(
    method,
    api + "configuration/mail",
    mailSettings ? { mailSettings } : undefined,
    headers,
  );
}

// the site API, as someone who can edit the site or as a visitor
async function siteApi(method, suffix, data, visitor) {
  const headers = {};
  if (!visitor) {
    headers.Authorization = "Bearer " + runtime.jwt;
    headers["X-HAXCMS-Site-Token"] = await fetchSiteToken(runtime, SITE);
  }
  return request(
    method,
    siteUrl(runtime, SITE) + "x/api/v1/" + suffix,
    data,
    headers,
  );
}

// the scheduled job that sends what waits; only there while something does
async function schedules(method, suffix, data) {
  return request(
    method,
    runtime.baseUrl + "/system/api/v1/configuration/schedules" + suffix,
    data,
    await systemHeaders(),
  );
}
async function mailJob() {
  const res = await schedules("GET", "");
  assert.strictEqual(res.status, 200, JSON.stringify(res.data));
  return res.data.data.jobs.find((one) => one.key === "core:mail");
}
const runMailJob = () => schedules("POST", "/run", { job: "core:mail" });

// what the block does in the browser: the quiet check, then the answers
async function sendContact(words) {
  const asked = await siteApi(
    "GET",
    "plugins/forms/forms/" + CONTACT + "/check",
    undefined,
    true,
  );
  assert.strictEqual(asked.status, 200, JSON.stringify(asked.data));
  const { check, bits } = asked.data.data || asked.data;
  let n = 0;
  while (
    crypto
      .createHash("sha256")
      .update(check + ":" + n)
      .digest()
      .readUInt32BE(0) >>>
      (32 - bits) !==
    0
  ) {
    n += 1;
  }
  return siteApi(
    "POST",
    "plugins/forms/forms/" + CONTACT + "/submissions",
    {
      values: { f2: words },
      name: "Grace Visitor",
      email: "grace@visitor.example",
      check: check + ":" + n,
    },
    true,
  );
}

test(
  "a form's submission is emailed to the address in the settings",
  { timeout: 180000 },
  async () => {
    const address = runtime.baseUrl + "/";
    const saved = await mailServer("PATCH", {
      host: TEST_MAIL.host,
      port: smtp.port,
      security: "none",
      username: "",
      fromAddress: "hax@install.example",
      fromName: "Our HAX",
      address,
    });
    assert.strictEqual(saved.status, 200, JSON.stringify(saved.data));
    await createSiteViaApi(runtime, SITE);
    for (const id of ["views", "forms"]) {
      const on = await siteApi("POST", "plugins/" + id + "/enable", {});
      assert.strictEqual(on.status, 200, id + " " + JSON.stringify(on.data));
    }
    const typo = await siteApi("POST", "plugins/forms/settings", {
      notify: "ada@editor",
    });
    assert.strictEqual(typo.status, 422, JSON.stringify(typo.data));
    const set = await siteApi("POST", "plugins/forms/settings", {
      notify: "ada@editor.example",
    });
    assert.strictEqual(set.status, 200, JSON.stringify(set.data));

    const sent = await sendContact("Private words");
    assert.strictEqual(sent.status, 200, JSON.stringify(sent.data));
    await waitFor(() => smtp.messages.length > 0, 20000);
    assert.strictEqual(smtp.messages.length, 1);
    assert.deepEqual(smtp.messages[0].to, ["ada@editor.example"]);
    const raw = smtp.messages[0].raw.replace(/=\r?\n/g, "");
    assert.match(raw, /^From: "?Our HAX"? <hax@install\.example>/m);
    assert.match(raw, /^Subject: New submission: Contact/m);
    assert.ok(raw.includes(siteUrl(runtime, SITE)), raw);
    assert.ok(!/Private|Grace|visitor\.example/.test(raw), raw);

    const port = smtp.port;
    await smtp.close();
    smtp = null;
    const later = await sendContact("Later words");
    assert.strictEqual(later.status, 200, JSON.stringify(later.data));
    let job = null;
    await waitFor(async () => {
      job = await mailJob();
      return job !== undefined;
    }, 20000);
    assert.strictEqual(job.title, "Send email that is waiting");
    const failed = await runMailJob();
    assert.strictEqual(failed.data.data.outcome, "failed");
    assert.match((await mailJob()).error, /could not be reached/);
    smtp = await startSmtpServer({ host: TEST_MAIL.listen, port });
    const ran = await runMailJob();
    assert.strictEqual(ran.data.data.outcome, "ran", JSON.stringify(ran.data));
    assert.strictEqual(smtp.messages.length, 1);
    assert.deepEqual(smtp.messages[0].to, ["ada@editor.example"]);
    assert.strictEqual(await mailJob(), undefined);

    const off = await siteApi("POST", "plugins/forms/settings", { notify: "" });
    assert.strictEqual(off.status, 200, JSON.stringify(off.data));
    const again = await sendContact("More words");
    assert.strictEqual(again.status, 200, JSON.stringify(again.data));
    await new Promise((resolve) => setTimeout(resolve, 1500));
    assert.strictEqual(smtp.messages.length, 1);
  },
);
