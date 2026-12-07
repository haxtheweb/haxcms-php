'use strict'

// Shared helpers for the deployment checks (haxtheweb/issues#3466): runbook
// rows run against a real dev or staging deployment in a real, already
// signed-in Chrome. Nothing here signs in, stores a password or names a
// host: the hosts come from the environment.
//
// Invariants:
// - Every navigation and every write is checked against
//   HAX_DEPLOY_ALLOWED_HOSTS (and HAX_DEPLOY_ALLOWED_PATH when set). Any
//   other address stops the run before the action.
// - Writes happen only with HAX_DEPLOY_WRITE=1, and only to a site whose
//   folder name starts with "e2e".
// - Data is judged from site.json and page files read back over HTTP, not
//   from what the screen shows.

const puppeteer = require('puppeteer-core')

function env(name, fallback) {
  const value = process.env[name]
  return typeof value === 'string' && value.trim() !== '' ? value.trim() : fallback
}

function list(name) {
  return env(name, '')
    .split(',')
    .map((item) => item.trim())
    .filter((item) => item !== '')
}

const ALLOWED_HOSTS = list('HAX_DEPLOY_ALLOWED_HOSTS')
const ALLOWED_PATH = env('HAX_DEPLOY_ALLOWED_PATH', '')
const WRITES_ALLOWED = env('HAX_DEPLOY_WRITE', '') === '1'

// a reason this address may not be used, or null when it may
function refusal(address) {
  let url
  try {
    url = new URL(address)
  } catch (e) {
    return 'not a full address: ' + address
  }
  if (ALLOWED_HOSTS.length === 0) {
    return 'HAX_DEPLOY_ALLOWED_HOSTS is not set'
  }
  if (ALLOWED_HOSTS.indexOf(url.hostname) === -1) {
    return 'host is not on HAX_DEPLOY_ALLOWED_HOSTS'
  }
  if (ALLOWED_PATH && url.pathname.indexOf(ALLOWED_PATH) !== 0) {
    return 'path is outside HAX_DEPLOY_ALLOWED_PATH'
  }
  return null
}

function assertAllowed(address) {
  const why = refusal(address)
  if (why) {
    throw new Error('Stopped before acting: ' + why)
  }
}

// the site folder name in a site address: .../sites/<name>/...
function siteNameOf(siteUrl) {
  const match = /\/sites\/([^/]+)\/?/.exec(new URL(siteUrl).pathname)
  return match ? decodeURIComponent(match[1]) : ''
}

function assertWritable(siteUrl) {
  assertAllowed(siteUrl)
  if (!WRITES_ALLOWED) {
    throw new Error('Stopped before writing: HAX_DEPLOY_WRITE is not 1')
  }
  if (siteNameOf(siteUrl).toLowerCase().indexOf('e2e') !== 0) {
    throw new Error('Stopped before writing: only sites named e2e* are written to')
  }
}

// a site this run may make, copy, archive or restore by machine name
function assertWritableName(name) {
  if (!WRITES_ALLOWED) {
    throw new Error('Stopped before writing: HAX_DEPLOY_WRITE is not 1')
  }
  if (String(name || '').toLowerCase().indexOf('e2e') !== 0) {
    throw new Error('Stopped before writing: only sites named e2e* are written to')
  }
}

// Connect to a Chrome the person started and signed in themselves, e.g.
//   google-chrome --remote-debugging-port=9222 --user-data-dir=<a test profile>
// HAX_DEPLOY_BROWSER_URL is that debugging address (default 127.0.0.1:9222).
async function connect() {
  const browser = await puppeteer.connect({
    browserURL: env('HAX_DEPLOY_BROWSER_URL', 'http://127.0.0.1:9222'),
    defaultViewport: { width: 1280, height: 900 },
  })
  return browser
}

// A new tab that records console errors, failed requests and 4xx/5xx
// responses, so each check can report them.
async function openTab(browser) {
  const page = await browser.newPage()
  const seen = { consoleErrors: [], failed: [], badStatus: [] }
  page.on('console', (msg) => {
    if (msg.type() === 'error') {
      seen.consoleErrors.push(msg.text())
    }
  })
  page.on('pageerror', (err) => {
    seen.consoleErrors.push(err && err.message ? err.message : String(err))
  })
  page.on('requestfailed', (req) => {
    const failure = req.failure()
    seen.failed.push(req.url() + ' ' + (failure ? failure.errorText : ''))
  })
  page.on('response', (resp) => {
    if (resp.status() >= 400) {
      seen.badStatus.push(resp.status() + ' ' + resp.url())
    }
  })
  // refuse any navigation off the allowed hosts before it happens
  await page.setRequestInterception(true)
  page.on('request', (req) => {
    if (req.isNavigationRequest() && req.frame() === page.mainFrame() && refusal(req.url())) {
      seen.failed.push('blocked navigation ' + req.url())
      req.abort('blockedbyclient')
      return
    }
    req.continue()
  })
  return { page, seen }
}

async function go(page, address) {
  assertAllowed(address)
  return page.goto(address, { waitUntil: 'networkidle2', timeout: 60000 })
}

function withSlash(address) {
  return address.endsWith('/') ? address : address + '/'
}

// site.json as it is on the server now (never a cached copy)
async function readSiteJson(page, siteUrl) {
  const address = withSlash(siteUrl) + 'site.json?nocache=' + Date.now()
  assertAllowed(address)
  return page.evaluate(async (url) => {
    const response = await fetch(url, { cache: 'no-store', credentials: 'include' })
    if (!response.ok) {
      throw new Error('site.json answered ' + response.status)
    }
    return response.json()
  }, address)
}

// the page file for an item, or null when it is not served
async function readPageFile(page, siteUrl, item) {
  const address = withSlash(siteUrl) + item.location + '?nocache=' + Date.now()
  assertAllowed(address)
  return page.evaluate(async (url) => {
    const response = await fetch(url, { cache: 'no-store', credentials: 'include' })
    return response.ok ? response.text() : null
  }, address)
}

// Send a whole outline through the editor, the way Structure's Save does:
// the editor's own client adds the session and site token.
async function saveOutline(page, items) {
  return page.evaluate(
    (outline) =>
      new Promise((resolve) => {
        const done = (e) => {
          globalThis.removeEventListener('haxcms-admin-save-result', done)
          resolve(e && e.detail ? JSON.parse(JSON.stringify(e.detail)) : null)
        }
        globalThis.addEventListener('haxcms-admin-save-result', done)
        globalThis.dispatchEvent(new CustomEvent('haxcms-save-outline', { detail: outline }))
        setTimeout(() => done(null), 30000)
      }),
    items,
  )
}

// Call a site API operation through the editor's registry (same session).
async function siteCall(page, operation, params) {
  return page.evaluate(
    async (name, args) => {
      const registry = globalThis.MicroFrontendRegistry && globalThis.MicroFrontendRegistry.instance
      if (!registry || !registry.has(name)) {
        return { status: 0, data: { message: name + ' is not available here' } }
      }
      const response = await registry.call(name, args || {}, null, null)
      return JSON.parse(JSON.stringify(response || {}))
    },
    operation,
    params || {},
  )
}

// Call a workbench operation through app-hax's own client (same session and
// tokens the workbench buttons use), e.g. createSite, copySite, archiveSite.
async function workbenchCall(page, call, data) {
  await page.waitForFunction(
    () => !!(globalThis.AppHaxAPI && globalThis.AppHaxAPI.instance && globalThis.AppHaxAPI.instance.makeCall),
    { timeout: 60000 },
  )
  return page.evaluate(
    async (name, args) => {
      const response = await globalThis.AppHaxAPI.instance.makeCall(name, args || {})
      return JSON.parse(JSON.stringify(response || {}))
    },
    call,
    data || {},
  )
}

// wait until the editor's client can make these site operations
async function waitForSiteOps(page, names) {
  await page.waitForFunction(
    (wanted) => {
      const registry = globalThis.MicroFrontendRegistry && globalThis.MicroFrontendRegistry.instance
      return !!registry && wanted.every((name) => registry.has(name))
    },
    { timeout: 60000 },
    names,
  )
}

// outline items as Structure sends them, with changes for some ids
function outlineFrom(items, changes) {
  return items.map((item) => {
    const change = changes && changes[item.id] ? changes[item.id] : {}
    return Object.assign(
      {
        id: item.id,
        title: item.title,
        parent: item.parent,
        indent: item.indent,
        order: item.order,
        slug: item.slug,
        metadata: item.metadata || {},
      },
      change,
    )
  })
}

module.exports = {
  ALLOWED_HOSTS,
  WRITES_ALLOWED,
  env,
  list,
  refusal,
  assertAllowed,
  assertWritable,
  assertWritableName,
  siteNameOf,
  connect,
  openTab,
  go,
  readSiteJson,
  readPageFile,
  saveOutline,
  siteCall,
  workbenchCall,
  waitForSiteOps,
  outlineFrom,
}
