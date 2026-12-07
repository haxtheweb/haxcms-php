'use strict'

// Operation deployment checks (haxtheweb/issues#3466): the runbook rows that
// passed by hand on dev, scripted so staging (and every later deploy) gets
// the same pass without a person clicking through. Each check acts through
// the app's own clients (app-hax for the workbench, the editor's registry for
// a site), then reads the result back from the server: a 200 never passes on
// its own.
//
// Writes only with HAX_DEPLOY_WRITE=1, and only to sites named e2e*:
//
//   HAX_DEPLOY_ALLOWED_HOSTS  hosts this run may load (comma list)
//   HAX_DEPLOY_ALLOWED_PATH   optional path prefix every address must start with
//   HAX_DEPLOY_HOME           the signed-in workbench address
//   HAX_DEPLOY_E2E_SITE       the e2e site's address (…/sites/e2e…/)
//   HAX_DEPLOY_WRITE=1        allow writes
//   HAX_DEPLOY_BROWSER_URL    debugging address of the signed-in Chrome
//
// Runbook rows: 4 (create site), 9 (content save), 10 (uploads), plus page
// duplicate, site copy, archive and restore, and page and site exports.
// Sites this run makes are archived at the end (there is no site delete);
// pages it makes go to the e2e site's trash.

const test = require('node:test')
const assert = require('node:assert/strict')
const {
  env,
  connect,
  openTab,
  go,
  assertAllowed,
  assertWritable,
  assertWritableName,
  readSiteJson,
  readPageFile,
  saveOutline,
  siteCall,
  workbenchCall,
  waitForSiteOps,
  outlineFrom,
} = require('./helpers/deploy.cjs')

const HOME = env('HAX_DEPLOY_HOME', '')
const SITE = env('HAX_DEPLOY_E2E_SITE', '')
const STAMP = 'deploy-' + Date.now()
const NEW_SITE = 'e2e-ops-' + Date.now()

let browser = null
let bench = null
let tab = null
// machine names of sites this run made, archived at the end
const madeSites = []

const titled = (items, title) => items.find((item) => item.title === STAMP + ' ' + title)
const ours = (items) => items.filter((item) => String(item.title).indexOf(STAMP) === 0)
const okStatus = (response) => Number(response && response.status) === 200

function listOf(response) {
  const data = response && response.data
  if (Array.isArray(data)) return data
  if (data && Array.isArray(data.items)) return data.items
  return []
}

const nameOf = (site) => (site && site.metadata && site.metadata.site ? site.metadata.site.name : '')

async function liveSites() {
  return listOf(await workbenchCall(bench.page, 'getSitesList'))
}

async function archivedSites() {
  return listOf(await workbenchCall(bench.page, 'getArchivedSites'))
}

// make a page in the e2e site and return it as site.json has it
async function makePage(title, node) {
  const created = await siteCall(tab.page, '@site/createItem', {
    node: Object.assign({ title: STAMP + ' ' + title }, node || {}),
  })
  assert.ok(okStatus(created), 'the page was not created: ' + JSON.stringify(created.data || {}))
  const page = titled((await readSiteJson(tab.page, SITE)).items, title)
  assert.ok(page, 'the new page is in site.json')
  return page
}

// an export as the editor's Export menu fetches it: same session token
async function fetchExport(path) {
  const address = new URL(path, SITE.endsWith('/') ? SITE : SITE + '/').href
  assertAllowed(address)
  return tab.page.evaluate(async (url) => {
    const state = globalThis.__HAXCMSSiteApiRegistryState
    const jwt = state && state.auth && typeof state.auth.jwt === 'string' ? state.auth.jwt.trim() : ''
    const response = await fetch(url, {
      cache: 'no-store',
      credentials: 'include',
      headers: jwt ? { Authorization: 'Bearer ' + jwt } : {},
    })
    const bytes = new Uint8Array(await response.arrayBuffer())
    return {
      status: response.status,
      type: response.headers.get('content-type') || '',
      size: bytes.length,
      head: Array.from(bytes.slice(0, 8)),
      text: new TextDecoder().decode(bytes.slice(0, 4000)),
    }
  }, address)
}

test.before(async () => {
  assert.ok(HOME, 'set HAX_DEPLOY_HOME to the workbench address')
  assert.ok(SITE, 'set HAX_DEPLOY_E2E_SITE to an e2e site address')
  assertAllowed(HOME)
  assertWritable(SITE)
  assertWritableName(NEW_SITE)
  browser = await connect()
  bench = await openTab(browser)
  await go(bench.page, HOME)
  tab = await openTab(browser)
  await go(tab.page, SITE)
  await tab.page.waitForFunction(() => !!document.querySelector('haxcms-site-editor'), { timeout: 60000 })
  await waitForSiteOps(tab.page, ['@site/createItem', '@site/updateContentByIdOrSlug', '@site/createFile'])
})

test.after(async () => {
  if (tab) {
    try {
      const items = (await readSiteJson(tab.page, SITE)).items
      const mine = ours(items).map((item) => item.id)
      if (mine.length) {
        await saveOutline(tab.page, outlineFrom(items, Object.fromEntries(mine.map((id) => [id, { delete: true }]))))
      }
    } catch (e) {
      console.error('cleanup of e2e pages failed: ' + e.message)
    }
  }
  if (bench) {
    const live = await liveSites().catch(() => [])
    for (const name of madeSites) {
      if (!live.find((site) => nameOf(site) === name)) continue
      try {
        assertWritableName(name)
        await workbenchCall(bench.page, 'archiveSite', { site: { name } })
      } catch (e) {
        console.error('could not archive ' + name + ': ' + e.message)
      }
    }
  }
  for (const open of [tab, bench]) {
    if (open) await open.page.close().catch(() => {})
  }
  // leave the person's own Chrome running
  if (browser) browser.disconnect()
})

test('row 4 a new site is made, listed, and serves its site.json', async () => {
  const created = await workbenchCall(bench.page, 'createSite', {
    site: { name: NEW_SITE, description: 'deployment check ' + STAMP, theme: 'clean-one' },
    build: { type: 'website', structure: 'blank', items: null, files: null },
  })
  assert.ok(okStatus(created), 'createSite answered ' + (created && created.status))
  madeSites.push(NEW_SITE)
  const listed = (await liveSites()).find((site) => nameOf(site) === NEW_SITE)
  assert.ok(listed, 'the new site is in the workbench list')
  const address = new URL(listed.slug, HOME).href
  assertAllowed(address)
  const manifest = await readSiteJson(bench.page, address)
  assert.equal(nameOf(manifest), NEW_SITE, 'its site.json names it')
  assert.ok(Array.isArray(manifest.items) && manifest.items.length > 0, 'it starts with a page')
  assert.equal(manifest.metadata.theme.element, 'clean-one', 'it has the theme asked for')
})

test('a site copy gets its own name and the same pages', async () => {
  assert.ok(madeSites.includes(NEW_SITE), 'needs the site from row 4')
  const copied = await workbenchCall(bench.page, 'copySite', { site: { name: NEW_SITE } })
  assert.ok(okStatus(copied), 'copySite answered ' + (copied && copied.status))
  const copyName = copied.data && copied.data.name
  assert.ok(copyName && copyName !== NEW_SITE, 'the copy has a new name')
  assertWritableName(copyName)
  madeSites.push(copyName)
  const live = await liveSites()
  const source = live.find((site) => nameOf(site) === NEW_SITE)
  const copy = live.find((site) => nameOf(site) === copyName)
  assert.ok(copy, 'the copy is in the workbench list')
  const from = await readSiteJson(bench.page, new URL(source.slug, HOME).href)
  const to = await readSiteJson(bench.page, new URL(copy.slug, HOME).href)
  assert.deepEqual(
    to.items.map((item) => item.title),
    from.items.map((item) => item.title),
    'the copy has the same pages',
  )
  assert.notEqual(to.id, from.id, 'the copy is its own site')
})

test('archive takes a site off the list and restore brings it back', async () => {
  assert.ok(madeSites.includes(NEW_SITE), 'needs the site from row 4')
  assertWritableName(NEW_SITE)
  const archived = await workbenchCall(bench.page, 'archiveSite', { site: { name: NEW_SITE } })
  assert.ok(okStatus(archived), 'archiveSite answered ' + (archived && archived.status))
  const archivedName = (archived.data && archived.data.archivedName) || NEW_SITE
  assert.equal((await liveSites()).find((site) => nameOf(site) === NEW_SITE), undefined, 'gone from the live list')
  assert.ok(
    (await archivedSites()).find((site) => site.archivedName === archivedName),
    'listed among archived sites',
  )
  const restored = await workbenchCall(bench.page, 'restoreArchivedSite', { archivedName })
  assert.ok(okStatus(restored), 'restoreArchivedSite answered ' + (restored && restored.status))
  const back = (await liveSites()).find((site) => nameOf(site) === NEW_SITE)
  assert.ok(back, 'back in the live list under its own name')
  const manifest = await readSiteJson(bench.page, new URL(back.slug, HOME).href)
  assert.equal(nameOf(manifest), NEW_SITE, 'its site.json still loads')
})

test('row 9 a content save keeps the page-break and the new content', async () => {
  const page = await makePage('Content save', { contents: '<p>first</p>' })
  const before = await readPageFile(tab.page, SITE, page)
  assert.ok(before, 'the page file is served')
  const marker = STAMP + ' saved paragraph'
  const body = before + '\n<p>' + marker + '</p>'
  const saved = await siteCall(tab.page, '@site/updateContentByIdOrSlug', {
    idOrSlug: page.id,
    body,
    node: { id: page.id, body },
  })
  assert.ok(okStatus(saved), 'the save answered ' + saved.status)
  const after = await readPageFile(tab.page, SITE, page)
  assert.ok(after.includes(marker), 'the new paragraph is in the page file')
  assert.ok(after.includes('first'), 'the earlier content is kept')
  const now = titled((await readSiteJson(tab.page, SITE)).items, 'Content save')
  assert.ok(now, 'the page keeps its title (the page-break did not blank it)')
  assert.equal(now.slug, page.slug, 'and its slug')
})

test('a duplicated page gets its own id with the same content', async () => {
  const source = await makePage('Duplicate source', { contents: '<p>' + STAMP + ' copy me</p>' })
  const copy = await makePage('Duplicate copy', { duplicate: source.id })
  assert.notEqual(copy.id, source.id, 'the copy is its own page')
  assert.notEqual(copy.slug, source.slug, 'with its own slug')
  const text = await readPageFile(tab.page, SITE, copy)
  assert.ok(text && text.includes(STAMP + ' copy me'), 'the copy has the source content')
})

test('row 10 an upload is stored, served, and can be removed', async () => {
  const page = await makePage('Upload')
  const uploaded = await tab.page.evaluate(async (nodeId, name) => {
    const canvas = document.createElement('canvas')
    canvas.width = 8
    canvas.height = 8
    const ctx = canvas.getContext('2d')
    ctx.fillStyle = '#1e407c'
    ctx.fillRect(0, 0, 8, 8)
    const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'))
    const form = new FormData()
    form.append('upload', blob, name)
    form.append('nodeId', nodeId)
    const response = await globalThis.MicroFrontendRegistry.instance.call('@site/createFile', form, null, null)
    return JSON.parse(JSON.stringify(response || {}))
  }, page.id, STAMP + '.png')
  assert.ok(okStatus(uploaded), 'the upload answered ' + uploaded.status)
  const file = uploaded.data && uploaded.data.file
  assert.ok(file && file.url && file.uuid, 'the upload returns its address and id')
  const address = new URL(file.url, SITE.endsWith('/') ? SITE : SITE + '/').href
  assertAllowed(address)
  const served = await tab.page.evaluate(async (url) => {
    const response = await fetch(url, { cache: 'no-store', credentials: 'include' })
    return { status: response.status, type: response.headers.get('content-type') || '' }
  }, address)
  assert.equal(served.status, 200, 'the file is served')
  assert.match(served.type, /image\/png/, 'as a png')
  const removed = await siteCall(tab.page, '@site/deleteFileByUuid', { fileUuid: file.uuid })
  assert.ok(okStatus(removed), 'the file delete answered ' + removed.status)
})

// page exports: text ones read as their format, binary ones start with
// their file signature (%PDF, and PK for the zip inside docx and epub)
const PDF = [0x25, 0x50, 0x44, 0x46]
const ZIP = [0x50, 0x4b]
const startsWith = (head, magic) => magic.every((byte, i) => head[i] === byte)

test('page exports come back in every format', async () => {
  const page = await makePage('Export', { contents: '<p>' + STAMP + ' export text</p>' })
  const formats = {
    html: (r) => r.text.includes('export text'),
    md: (r) => r.text.includes('export text'),
    json: (r) => r.text.trim().startsWith('{') || r.text.trim().startsWith('['),
    yaml: (r) => r.text.length > 0 && !r.text.trim().startsWith('<'),
    pdf: (r) => startsWith(r.head, PDF),
    docx: (r) => startsWith(r.head, ZIP),
  }
  for (const [format, check] of Object.entries(formats)) {
    const result = await fetchExport('x/api/v1/items/' + encodeURIComponent(page.id) + '/export/' + format)
    assert.equal(result.status, 200, format + ' export answered ' + result.status)
    assert.ok(result.size > 0, format + ' export is not empty')
    assert.ok(check(result), format + ' export is not ' + format + ' (' + result.type + ')')
  }
})

test('site exports come back as html, markdown, docx and epub', async () => {
  const formats = {
    html: (r) => /<html|<!doctype/i.test(r.text),
    md: (r) => r.text.length > 0 && !r.text.trim().startsWith('<'),
    docx: (r) => startsWith(r.head, ZIP),
    epub: (r) => startsWith(r.head, ZIP),
  }
  for (const [format, check] of Object.entries(formats)) {
    const result = await fetchExport('x/api/v1/site/export/' + format)
    assert.equal(result.status, 200, format + ' site export answered ' + result.status)
    assert.ok(check(result), format + ' site export is not ' + format + ' (' + result.type + ')')
  }
})
