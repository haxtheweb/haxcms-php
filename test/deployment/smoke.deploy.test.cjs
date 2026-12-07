'use strict'

// Read-only deployment smoke checks (haxtheweb/issues#3466). Safe on dev,
// staging and, after launch, production: nothing here saves anything.
//
//   HAX_DEPLOY_ALLOWED_HOSTS  hosts this run may load (comma list)
//   HAX_DEPLOY_ALLOWED_PATH   optional path prefix every address must start with
//   HAX_DEPLOY_HOME           the signed-in workbench address to load
//   HAX_DEPLOY_LEGACY_URLS    site pages to open read-only (comma list)
//   HAX_DEPLOY_CONSENT_PAGE   a published page with a YouTube video-player
//   HAX_DEPLOY_SHOWS_VERSION=1  this host shows its server version on purpose
//                             (dev); skips the version check
//   HAX_DEPLOY_BROWSER_URL    debugging address of the signed-in Chrome
//
// Runbook rows: 11 (cache and CDN), 12 (no in-app upgrade on a managed
// deployment), 13 (consent gate), the go-live Apache version check, and the
// legacy content pass.

const test = require('node:test')
const assert = require('node:assert/strict')
const { env, list, connect, openTab, go, assertAllowed, workbenchCall } = require('./helpers/deploy.cjs')

const HOME = env('HAX_DEPLOY_HOME', '')
const LEGACY = list('HAX_DEPLOY_LEGACY_URLS')
const CONSENT_PAGE = env('HAX_DEPLOY_CONSENT_PAGE', '')
const SHOWS_VERSION = env('HAX_DEPLOY_SHOWS_VERSION', '') === '1'

let browser = null

test.before(async () => {
  assert.ok(HOME, 'set HAX_DEPLOY_HOME to the workbench address')
  assertAllowed(HOME)
  browser = await connect()
})

test.after(async () => {
  // leave the person's own Chrome running
  if (browser) {
    browser.disconnect()
  }
})

test('workbench loads signed in, with no console errors or failed requests', async () => {
  const { page, seen } = await openTab(browser)
  try {
    const response = await go(page, HOME)
    assert.ok(response && response.status() < 400, 'workbench answered ' + (response ? response.status() : 'nothing'))
    assert.deepEqual(seen.consoleErrors, [], 'console errors')
    assert.deepEqual(seen.failed, [], 'failed requests')
    assert.deepEqual(seen.badStatus, [], '4xx/5xx responses')
  } finally {
    await page.close()
  }
})

test('the web server does not say its version', { skip: SHOWS_VERSION && 'HAX_DEPLOY_SHOWS_VERSION=1 (dev shows it on purpose)' }, async () => {
  const { page } = await openTab(browser)
  try {
    const ok = await go(page, HOME)
    const missing = await go(page, new URL('this-page-does-not-exist-' + Date.now(), HOME).href)
    for (const response of [ok, missing]) {
      const server = (response && response.headers().server) || ''
      assert.doesNotMatch(server, /\d/, 'Server header names a version: ' + server)
    }
    const body = await page.evaluate(() => document.body ? document.body.innerText : '')
    assert.doesNotMatch(body, /Apache\/\d/, 'the error page names the Apache version')
  } finally {
    await page.close()
  }
})

test('the too-large-header error page does not say the server version', async () => {
  const { page } = await openTab(browser)
  try {
    // one oversized header, sent only from this tab: the server refuses it
    // (431 or 400) without it ever reaching HAXcms
    await page.setExtraHTTPHeaders({ 'X-Hax-Deploy-Padding': 'a'.repeat(40000) })
    const response = await go(page, HOME)
    const status = response ? response.status() : 0
    assert.ok(status === 431 || status === 400, 'expected the server to refuse, got ' + status)
    if (!SHOWS_VERSION) {
      const server = (response && response.headers().server) || ''
      assert.doesNotMatch(server, /\d/, 'Server header names a version: ' + server)
      const body = await page.evaluate(() => document.body ? document.body.innerText : '')
      assert.doesNotMatch(body, /Apache\/\d/, 'the 431 page names the Apache version')
    }
  } finally {
    await page.close()
  }
})

test('shared assets under /cdn/ load', async (t) => {
  const { page, seen } = await openTab(browser)
  try {
    await go(page, HOME)
    const cdn = await page.evaluate(() =>
      performance
        .getEntriesByType('resource')
        .map((entry) => entry.name)
        .filter((name) => name.indexOf('/cdn/') !== -1),
    )
    if (cdn.length === 0) {
      t.skip('this page loads nothing from /cdn/')
      return
    }
    const broken = seen.badStatus.filter((line) => line.indexOf('/cdn/') !== -1)
    assert.deepEqual(broken, [], '/cdn/ assets that failed')
  } finally {
    await page.close()
  }
})

for (const address of LEGACY) {
  test('legacy page renders: ' + new URL(address).pathname, async () => {
    const { page, seen } = await openTab(browser)
    try {
      const response = await go(page, address)
      assert.ok(response && response.status() < 400, 'page answered ' + (response ? response.status() : 'nothing'))
      // custom elements that never upgraded mean a missing definition
      const undefinedTags = await page.evaluate(() => {
        const tags = new Set()
        const walk = (root) => {
          root.querySelectorAll('*').forEach((el) => {
            if (el.localName.indexOf('-') !== -1 && !customElements.get(el.localName)) {
              tags.add(el.localName)
            }
            if (el.shadowRoot) {
              walk(el.shadowRoot)
            }
          })
        }
        walk(document)
        return Array.from(tags)
      })
      assert.deepEqual(undefinedTags, [], 'elements that never loaded')
      assert.deepEqual(seen.consoleErrors, [], 'console errors')
      assert.deepEqual(
        seen.badStatus.filter((line) => /\/(cdn|build)\//.test(line)),
        [],
        'element or /cdn/ files that failed',
      )
    } finally {
      await page.close()
    }
  })
}

test('row 12 a managed deployment offers no in-app upgrade or update check', async () => {
  const { page } = await openTab(browser)
  try {
    await go(page, HOME)
    const status = await workbenchCall(page, 'systemStatus')
    assert.equal(Number(status.status), 200, 'system status answered ' + status.status)
    const update = status.data && status.data.update
    assert.ok(update, 'system status reports update awareness')
    assert.equal(update.managed, true, 'the deployment reports itself as managed')
    assert.equal(update.checkEnabled, false, 'outbound update checks are off')
  } finally {
    await page.close()
  }
})

// hosts a video embed may only reach after the visitor agrees
const THIRD_PARTY = /(^|\.)(youtube\.com|youtube-nocookie\.com|ytimg\.com|googlevideo\.com|google\.com|doubleclick\.net|googletagmanager\.com|google-analytics\.com)$/

test('row 13 a signed-out visitor reaches no video host before agreeing', { skip: !CONSENT_PAGE && 'set HAX_DEPLOY_CONSENT_PAGE to run' }, async () => {
  assertAllowed(CONSENT_PAGE)
  // a fresh context: signed out, with no stored consent choice
  const context = await browser.createBrowserContext()
  try {
    const { page } = await openTab(context)
    const reached = []
    page.on('request', (req) => {
      try {
        const host = new URL(req.url()).hostname
        if (THIRD_PARTY.test(host)) reached.push(req.url())
      } catch {
        // data: and blob: addresses have no host
      }
    })
    await go(page, CONSENT_PAGE)
    // give lazy players time to start
    await new Promise((resolve) => setTimeout(resolve, 5000))
    const gates = await page.evaluate(() => {
      let count = 0
      const walk = (root) => {
        for (const el of root.querySelectorAll('*')) {
          if (el.localName === 'hax-consent-gate') count++
          if (el.shadowRoot) walk(el.shadowRoot)
        }
      }
      walk(document)
      return count
    })
    assert.deepEqual(reached, [], 'requests to video or tracking hosts before consent')
    assert.ok(gates > 0, 'the page shows a consent gate in place of the video')
  } finally {
    await context.close()
  }
})
