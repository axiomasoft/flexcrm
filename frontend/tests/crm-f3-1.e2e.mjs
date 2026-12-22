import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { mkdirSync } from 'node:fs'
import { createHash, randomUUID } from 'node:crypto'
import { readFile, writeFile } from 'node:fs/promises'
import { setTimeout as delay } from 'node:timers/promises'

const origin = process.env.FLEXCRM_F31_ORIGIN
const drive = process.env.FLEXCRM_F31_DRIVE_ID
const lastName = process.env.FLEXCRM_F31_LAST_NAME
const artifact = process.env.FLEXCRM_F31_ARTIFACTS
assert.ok(origin && drive && lastName && artifact && process.env.FLEXCRM_F31_STORAGE_STATE, 'F3.1 requires the isolated live workspace and seeded drive')
mkdirSync(artifact, { recursive: true })
const scenario = process.env.FLEXCRM_F31_CASE ?? 'cancel'
assert.ok(['cancel', 'download'].includes(scenario))
const browser = await chromium.launch({ headless: true })
async function chooseView(page, name) {
  const radio = page.getByRole('radio', { name, exact: true })
  await page.locator('label').filter({ has: radio }).click()
  await page.getByRole('radio', { name, exact: true, checked: true }).waitFor({ state: 'attached' })
  assert.equal(await radio.isChecked(), true)
}
async function exercise(context) {
  const page = await context.newPage()
  const results = []
  page.on('response', (response) => {
    const url = new URL(response.url())
    if (url.pathname === '/api/v1/files/drive-page' || url.pathname === '/api/v1/files/recent')
      results.push({ path: url.pathname, status: response.status() })
  })
  await page.goto(`${origin}/drive/files?drive=${encodeURIComponent(drive)}`)
  const first = page.getByRole('listbox', { name: 'Файлы диска' })
  await first.waitFor()
  if (scenario === 'download') {
    // The full root is at the folder limit. Use an existing empty child for the upload.
    const child = page.getByRole('option').filter({ hasText: 'entry-00001' })
    const childId = await child.getAttribute('data-node-id')
    assert.ok(childId)
    const folder = page.waitForResponse(r => {
      const url = new URL(r.url())
      return url.pathname === '/api/v1/files/drive-page' && url.searchParams.get('parentId') === childId
    })
    await child.dblclick()
    const opened = await folder
    assert.equal(opened.status(), 200)
    const listing = await opened.json()
    assert.equal(listing.breadcrumbs.at(-1).id, childId)
    assert.equal(listing.total, 0)
    return exerciseDownload(page)
  }
  await page.screenshot({ path: `${artifact}/drive-before.png`, fullPage: true })
  const search = page.getByPlaceholder('Поиск на диске')
  const found = page.waitForResponse((response) => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/files/drive-page' && url.searchParams.get('q') === lastName && response.ok()
  })
  await search.fill(lastName)
  const payload = await (await found).json()
  assert.ok(payload.items.some((node) => node.name === lastName))
  const item = page.getByRole('option').filter({ hasText: lastName })
  await item.click()
  await chooseView(page, 'Список')
  const selectionCount = page.locator('.fx-selection-bar__count').filter({ hasText: /^Выбрано: 1$/ })
  await selectionCount.waitFor()
  await page.screenshot({ path: `${artifact}/drive-search-list.png`, fullPage: true })
  await chooseView(page, 'Недавние')
  await selectionCount.waitFor({ state: 'hidden' })
  assert.ok(results.some((result) => result.path === '/api/v1/files/drive-page' && result.status === 200))
  await chooseView(page, 'Файлы')
  const fresh = page.waitForResponse(r => {
    const url = new URL(r.url())
    return url.pathname === '/api/v1/files/drive-page' && !url.searchParams.get('q')
  })
  await search.fill('')
  const settled = await fresh
  assert.equal(settled.status(), 200)
  assert.equal((await settled.json()).total, 10000)
  await page.getByRole('option').filter({ hasText: 'entry-00001' }).waitFor()

  const cancelledName = `cancelled-f31-${Date.now()}.txt`
  let releasePart
  const heldPart = new Promise((resolve) => { releasePart = resolve })
  await page.route('**/api/v1/files/uploads/tus/*', async (route) => {
    if (route.request().method() !== 'PATCH') return route.continue()
    await heldPart
    await route.abort().catch(() => undefined)
  })
  const created = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/v1/files/uploads/tus'
    && response.request().method() === 'POST' && response.status() === 201)
  await page.locator('input[type=file]').setInputFiles({ name: cancelledName, mimeType: 'text/plain', buffer: Buffer.alloc(2 * 1024 * 1024, 97) })
  await created
  await page.getByRole('button', { name: 'Отменить загрузку' }).click()
  releasePart()
  await page.getByText('Отменено').waitFor()
  await page.unroute('**/api/v1/files/uploads/tus/*')
  await page.reload()
  const absent = page.waitForResponse((response) => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/files/drive-page' && url.searchParams.get('q') === cancelledName && response.ok()
  })
  await page.getByPlaceholder('Поиск на диске').fill(cancelledName)
  assert.equal((await (await absent).json()).items.length, 0)
  await page.screenshot({ path: `${artifact}/drive-cancelled.png`, fullPage: true })
}

try {
  const context = await browser.newContext({ storageState: process.env.FLEXCRM_F31_STORAGE_STATE })
  await exercise(context)
  await context.close()
} finally {
  await browser.close()
}

async function exerciseDownload(page) {
  const marker = randomUUID()
  const name = '000-' + marker + '.txt'
  const bytes = Buffer.from('Synthetic Drive download ' + marker + '\n')
  const log = { drive, marker, responses: [], downloads: [] }
  const save = () => writeFile(artifact + '/download.json', JSON.stringify(log, null, 2))
  const status = (method, path) => page.waitForResponse(r =>
    r.request().method() === method && new URL(r.url()).pathname === path)
  const shot = label => page.screenshot({ path: artifact + '/' + label + '.png', animations: 'disabled' })
  const waitFor = async (label, condition) => {
    const until = Date.now() + 30000
    while (Date.now() < until) {
      if (await condition()) return
      await delay(100)
    }
    assert.fail(label)
  }
  page.on('download', file => log.downloads.push(file.suggestedFilename()))
  page.on('response', r => {
    const path = new URL(r.url()).pathname
    if (path.startsWith('/api/vaulter/v1/') || path.startsWith('/api/v1/files/'))
      log.responses.push([r.request().method(), path, r.status()])
  })
  try {
    const [created, complete] = await Promise.all([
      status('POST', '/api/v1/files/uploads/tus'),
      status('POST', '/api/v1/files/uploads/complete'),
      page.locator('input[type=file]').setInputFiles({ name, mimeType: 'text/plain', buffer: bytes }),
    ])
    assert.equal(created.status(), 201)
    assert.ok(complete.ok())
    const { node_id: id, revision_id: revision } = await complete.json()
    for (const value of [id, revision]) assert.match(value, /^[a-f0-9-]{36}$/)
    log.node = id
    log.revision = revision
    log.sha256 = createHash('sha256').update(bytes).digest('hex')
    // Complete returns before the uploader fetches the new node. Wait for that read
    // before repeating exactly the same command with the same account and role.
    await waitFor('Expected the new node to be readable', () =>
      log.responses.some(([method, path, status]) =>
        method === 'GET' && path === '/api/vaulter/v1/nodes/' + id && status === 200))
    await page.locator('[data-node-id="' + id + '"]').waitFor()
    const original = complete.request()
    const auth = await original.allHeaders()
    const repeat = {}
    for (const key of ['authorization', 'flexcrm-company-id', 'flexcrm-active-role', 'content-type', 'idempotency-key']) {
      assert.ok(auth[key])
      repeat[key] = auth[key]
    }
    const replay = await page.context().request.post(original.url(), {
      headers: repeat, data: original.postDataBuffer(), maxRedirects: 0,
    })
    log.replay = { status: replay.status(), original: complete.status(), key: repeat['idempotency-key'], upload: original.postDataJSON().uploadId }
    assert.equal(replay.status(), 200)
    assert.equal(replay.status(), complete.status())
    const again = await replay.json()
    assert.equal(again.node_id, id)
    assert.equal(again.revision_id, revision)
    log.replay.identicalResource = true
    await save()
    const row = page.locator('[data-node-id="' + id + '"]')
    const download = '/api/vaulter/v1/files/' + id + '/download'
    const mark = '/api/v1/files/nodes/' + id + '/record-view'
    // A non-unique prefix keeps the protected file name out of the route and input.
    const findRow = async () => {
      await page.getByPlaceholder('Поиск на диске').fill('000-')
      await row.waitFor()
    }
    await findRow()
    await page.reload()
    await findRow()

    // Wait for the owner's actual bytes, then retire this folder before delivering them to Vue.
    const pending = Promise.withResolvers()
    const release = Promise.withResolvers()
    await page.route('**' + download, async route => {
      try {
        const response = await route.fetch({ maxRedirects: 0 })
        assert.equal(response.status(), 200)
        assert.deepEqual(await response.body(), bytes)
        pending.resolve()
        await release.promise
        await route.fulfill({ response })
      } catch (error) { pending.reject(error) }
    }, { times: 1 })
    try {
      await row.dblclick()
      await waitFor('Expected an authorized file response', async () =>
        Promise.race([pending.promise.then(() => true), delay(100, false)]))
      const [recent] = await Promise.all([
        status('GET', '/api/v1/files/recent'),
        chooseView(page, 'Недавние'),
      ])
      assert.equal(recent.status(), 200)
      assert.ok(!(await recent.json()).items.some(item => item.id === id))
    } finally { release.resolve() }
    await page.unrouteAll({ behavior: 'wait' })
    await chooseView(page, 'Файлы')
    await findRow()
    assert.deepEqual(log.downloads, [])
    assert.ok(!log.responses.some(([, path]) => path === mark))
    log.retiredBeforeDelivery = true

    const [response, recorded, file] = await Promise.all([
      status('GET', download), status('POST', mark), page.waitForEvent('download'), row.dblclick(),
    ])
    assert.equal(response.status(), 200)
    assert.equal(recorded.status(), 204)
    assert.deepEqual(log.downloads, [name])
    assert.deepEqual(await readFile(await file.path()), bytes)
    await file.delete()
    await page.reload()
    await findRow()
    await row.click()
    await page.getByRole('button', { name: 'В избранное', exact: true }).click()
    await page.getByText('Выполнено 1', { exact: true }).click()
    await page.getByText(name + ' — В избранном', { exact: true }).waitFor()
    await row.getByRole('button', { name: 'Переименовать ' + name, exact: true }).click()
    const editor = page.locator('#rename-node')
    assert.equal(await editor.inputValue(), name)
    const before = page.url()
    await shot('download-before-revocation')
    // Synchronize with the isolated fixture. It withdraws the node ACL outside this browser session.
    await writeFile(artifact + '/revoke-request.json', JSON.stringify({ marker, drive, id, revision }), { flag: 'wx' })
    await waitFor('Expected a confirmed node ACL withdrawal', async () => {
      const ack = await readFile(artifact + '/revoked.json', 'utf8').catch(error => {
        if (error.code !== 'ENOENT') throw error
      })
      return !!ack && JSON.parse(ack).marker === marker
    })
    const allowed = response.request().headers()
    const headers = {}
    for (const key of ['authorization', 'flexcrm-company-id', 'flexcrm-active-role']) {
      assert.ok(allowed[key])
      headers[key] = allowed[key]
    }
    const denied = await page.context().request.get(origin + download, { headers, maxRedirects: 0 })
    assert.ok([403, 404].includes(denied.status()))
    assert.equal((await denied.body()).includes(bytes), false)
    log.deniedDownload = denied.status()
    await editor.fill('renamed-' + marker + '.txt')
    const [rename, refresh] = await Promise.all([
      status('PATCH', '/api/vaulter/v1/nodes/' + id),
      status('GET', '/api/v1/files/drive-page'),
      page.getByRole('button', { name: 'Сохранить', exact: true }).click(),
    ])
    assert.ok([403, 404].includes(rename.status()))
    assert.equal(refresh.status(), 200)
    assert.ok(!(await refresh.json()).items.some(item => item.id === id))
    await editor.waitFor({ state: 'detached' })
    await row.waitFor({ state: 'detached' })
    assert.equal(page.url(), before)
    assert.equal((await page.content()).includes(marker), false)
    assert.deepEqual(log.downloads, [name])
    log.revokedNameAbsent = true
    await shot('download-after-revocation')
    const [recentAfter] = await Promise.all([
      status('GET', '/api/v1/files/recent'),
      chooseView(page, 'Недавние'),
    ])
    assert.equal(recentAfter.status(), 200)
    assert.ok(!(await recentAfter.json()).items.some(item => item.id === id))
    log.revokedAbsentFromRecent = true
  } finally { await save() }
}
