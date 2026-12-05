'use strict'

// Read-only deployment smoke checks (haxtheweb/issues#3466). Safe on dev,
// staging and, after launch, production: nothing here saves anything.
//
//   HAX_DEPLOY_ALLOWED_HOSTS  hosts this run may load (comma list)
//   HAX_DEPLOY_ALLOWED_PATH   optional path prefix every address must start with
//   HAX_DEPLOY_HOME           the signed-in workbench address to load
//   HAX_DEPLOY_LEGACY_URLS    site pages to open read-only (comma list)
//   HAX_DEPLOY_BROWSER_URL    debugging address of the signed-in Chrome
//
// Runbook rows: 11 (cache and CDN), the go-live Apache version check, and
// the legacy content pass.

const test = require('node:test')
const assert = require('node:assert/strict')
const { env, list, connect, openTab, go, assertAllowed } = require('./helpers/deploy.cjs')

const HOME = env('HAX_DEPLOY_HOME', '')
const LEGACY = list('HAX_DEPLOY_LEGACY_URLS')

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

test('the web server does not say its version', async () => {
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
    const server = (response && response.headers().server) || ''
    assert.doesNotMatch(server, /\d/, 'Server header names a version: ' + server)
    const body = await page.evaluate(() => document.body ? document.body.innerText : '')
    assert.doesNotMatch(body, /Apache\/\d/, 'the 431 page names the Apache version')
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
