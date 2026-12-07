'use strict'

// Data-safety deployment checks (haxtheweb/issues#3466): the runbook's D rows
// that can run unattended. Each records site.json, acts through the editor's
// own client (the requests Structure and page saves send), reads site.json
// and page files back, and compares field by field: a 200 never passes on
// its own.
//
// Writes only with HAX_DEPLOY_WRITE=1, and only to a site named e2e*:
//
//   HAX_DEPLOY_ALLOWED_HOSTS  hosts this run may load (comma list)
//   HAX_DEPLOY_ALLOWED_PATH   optional path prefix every address must start with
//   HAX_DEPLOY_E2E_SITE       the e2e site's address (…/sites/e2e…/)
//   HAX_DEPLOY_WRITE=1        allow writes to that site
//   HAX_DEPLOY_BROWSER_URL    debugging address of the signed-in Chrome
//
// Every page this run makes has a title starting with the run stamp and is
// deleted at the end; the site itself is left for the next run.

const test = require('node:test')
const assert = require('node:assert/strict')
const {
  env,
  connect,
  openTab,
  go,
  assertWritable,
  readSiteJson,
  readPageFile,
  saveOutline,
  siteCall,
  outlineFrom,
} = require('./helpers/deploy.cjs')

const SITE = env('HAX_DEPLOY_E2E_SITE', '')
const STAMP = 'deploy-' + Date.now()

let browser = null
let tab = null

const titled = (items, title) => items.find((item) => item.title === STAMP + ' ' + title)
const byId = (items, id) => items.find((item) => item.id === id)
const ours = (items) => items.filter((item) => String(item.title).indexOf(STAMP) === 0)

// save, then read the outline back from the server
async function saveAndRead(items) {
  const result = await saveOutline(tab.page, items)
  assert.ok(result && result.ok, 'the outline save was not accepted')
  return (await readSiteJson(tab.page, SITE)).items
}

function newPage(title, extra) {
  return Object.assign(
    {
      id: STAMP + '-' + title.replace(/[^a-z0-9]/gi, '').toLowerCase(),
      title: STAMP + ' ' + title,
      parent: null,
      indent: 0,
      order: 900,
      metadata: {},
      new: true,
    },
    extra || {},
  )
}

test.before(async () => {
  assert.ok(SITE, 'set HAX_DEPLOY_E2E_SITE to an e2e site address')
  assertWritable(SITE)
  browser = await connect()
  tab = await openTab(browser)
  await go(tab.page, SITE)
  // the editor and its client must be ready before anything is sent
  await tab.page.waitForFunction(() => !!document.querySelector('haxcms-site-editor'), { timeout: 60000 })
})

test.after(async () => {
  if (tab) {
    try {
      // clean up every page this run made (they go to the site's trash)
      const items = (await readSiteJson(tab.page, SITE)).items
      const mine = ours(items).map((item) => item.id)
      if (mine.length) {
        await saveOutline(
          tab.page,
          outlineFrom(items, Object.fromEntries(mine.map((id) => [id, { delete: true }]))),
        )
      }
    } finally {
      await tab.page.close()
    }
  }
  if (browser) {
    browser.disconnect()
  }
})

test('D1 deleting a parent keeps its children, one level up, unchanged', async () => {
  let items = (await readSiteJson(tab.page, SITE)).items
  items = await saveAndRead(
    outlineFrom(items).concat([
      newPage('Parent'),
      newPage('Child one', { parent: newPage('Parent').id, indent: 1, order: 0 }),
      newPage('Child two', { parent: newPage('Parent').id, indent: 1, order: 1 }),
    ]),
  )
  const parent = titled(items, 'Parent')
  const one = titled(items, 'Child one')
  const two = titled(items, 'Child two')
  assert.ok(parent && one && two, 'the test pages were made')
  const oneFile = await readPageFile(tab.page, SITE, one)
  const twoFile = await readPageFile(tab.page, SITE, two)
  items = await saveAndRead(outlineFrom(items, { [parent.id]: { delete: true } }))
  assert.equal(byId(items, parent.id), undefined, 'the parent is gone')
  const oneAfter = byId(items, one.id)
  const twoAfter = byId(items, two.id)
  assert.ok(oneAfter && twoAfter, 'both children are still in site.json')
  assert.equal(oneAfter.parent, parent.parent, 'child one moved up into the parent\'s place')
  assert.equal(twoAfter.parent, parent.parent, 'child two moved up into the parent\'s place')
  assert.ok(Number(oneAfter.order) < Number(twoAfter.order), 'children kept their order')
  assert.equal(await readPageFile(tab.page, SITE, oneAfter), oneFile, 'child one\'s content is unchanged')
  assert.equal(await readPageFile(tab.page, SITE, twoAfter), twoFile, 'child two\'s content is unchanged')
})

test('D2 an outline save leaves untouched pages\' slugs alone', async () => {
  let items = (await readSiteJson(tab.page, SITE)).items
  items = await saveAndRead(
    outlineFrom(items).concat([newPage('Slug a'), newPage('Slug b', { order: 901 })]),
  )
  const before = new Map(items.map((item) => [item.id, item.slug]))
  const a = titled(items, 'Slug a')
  const b = titled(items, 'Slug b')
  items = await saveAndRead(outlineFrom(items, { [b.id]: { parent: a.id, indent: a.indent + 1, order: 0 } }))
  const changed = items
    .filter((item) => item.id !== b.id && before.has(item.id) && before.get(item.id) !== item.slug)
    .map((item) => item.title + ': ' + before.get(item.id) + ' -> ' + item.slug)
  assert.deepEqual(changed, [], 'pages whose slug changed without being touched')
})

test('D4 a lock set in Structure is saved and survives a reload', async () => {
  let items = (await readSiteJson(tab.page, SITE)).items
  items = await saveAndRead(outlineFrom(items).concat([newPage('Lock me')]))
  const page = titled(items, 'Lock me')
  const metadata = Object.assign({}, page.metadata || {}, { locked: true })
  items = await saveAndRead(outlineFrom(items, { [page.id]: { metadata: metadata, modified: true } }))
  assert.equal(Boolean(byId(items, page.id).metadata.locked), true, 'locked in site.json')
  await go(tab.page, SITE)
  items = (await readSiteJson(tab.page, SITE)).items
  assert.equal(Boolean(byId(items, page.id).metadata.locked), true, 'still locked after a reload')
})

test('D6 a deleted page waits in the trash and comes back with its content', async () => {
  let items = (await readSiteJson(tab.page, SITE)).items
  items = await saveAndRead(outlineFrom(items).concat([newPage('Trash me')]))
  const page = titled(items, 'Trash me')
  const content = await readPageFile(tab.page, SITE, page)
  items = await saveAndRead(outlineFrom(items, { [page.id]: { delete: true } }))
  assert.equal(byId(items, page.id), undefined, 'deleted from site.json')
  assert.equal(await readPageFile(tab.page, SITE, page), null, 'its file is no longer served')
  const listed = await siteCall(tab.page, '@site/listTrash')
  assert.equal(Number(listed.status), 200, 'the trash can be listed')
  const entry = listed.data.items.find((item) => item.itemId === page.id)
  assert.ok(entry, 'the page is in the trash')
  const restored = await siteCall(tab.page, '@site/restoreTrashItem', { trashId: entry.id })
  assert.equal(Number(restored.status), 200, 'the restore was accepted')
  items = (await readSiteJson(tab.page, SITE)).items
  const back = byId(items, page.id)
  assert.ok(back, 'back in site.json')
  assert.equal(await readPageFile(tab.page, SITE, back), content, 'same content as before')
})

test('D10 two page saves at once both land', async () => {
  let items = (await readSiteJson(tab.page, SITE)).items
  items = await saveAndRead(outlineFrom(items).concat([newPage('Race a'), newPage('Race b', { order: 901 })]))
  const a = titled(items, 'Race a')
  const b = titled(items, 'Race b')
  // two tabs, each renaming a different page at the same moment. Single-page
  // saves: two Structure saves from the same starting outline are a
  // different case (the later one sends every page as it saw it)
  const second = await openTab(browser)
  try {
    await go(second.page, SITE)
    await second.page.waitForFunction(() => !!document.querySelector('haxcms-site-editor'), { timeout: 60000 })
    const [first, other] = await Promise.all([
      siteCall(tab.page, '@site/updateItem', { idOrSlug: a.id, operation: 'setTitle', title: STAMP + ' Race a renamed' }),
      siteCall(second.page, '@site/updateItem', { idOrSlug: b.id, operation: 'setTitle', title: STAMP + ' Race b renamed' }),
    ])
    assert.equal(Number(first.status), 200, 'the first save was accepted')
    assert.equal(Number(other.status), 200, 'the second save was accepted')
  } finally {
    await second.page.close()
  }
  items = (await readSiteJson(tab.page, SITE)).items
  assert.equal(byId(items, a.id).title, STAMP + ' Race a renamed', 'the first save is in site.json')
  assert.equal(byId(items, b.id).title, STAMP + ' Race b renamed', 'the second save is in site.json')
})
