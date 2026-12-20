import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { mkdirSync, writeFileSync } from 'node:fs'
import { setTimeout as delay } from 'node:timers/promises'
import { chromium } from 'playwright'

// Disposable workspace. Two writers have direct grants on the document and workbook.
// The manager can revoke the first writer. The selected workbook cell starts empty.
function fixture(name) {
  const value = process.env['FLEXCRM_F33_' + name]
  assert.ok(value, 'Missing isolated F3.3 input ' + name)
  return value
}
const origin = new URL(fixture('ORIGIN')).origin
const output = fixture('ARTIFACTS')
const doc = fixture('DOCUMENT_ID')
const workbook = fixture('WORKBOOK_ID')
const roomWorkbook = process.env.FLEXCRM_F33_ROOM_WORKBOOK_ID || workbook
const actor = fixture('WRITER_ID')
const drive = fixture('DRIVE_ID')
const sheet = fixture('SHEET_ID')
const pin = fixture('PIN_ID')
for (const id of [doc, workbook, roomWorkbook, actor, drive, pin]) assert.match(id, /^[0-9a-f-]{36}$/)
const docs = '/api/v1/docs/' + doc
const book = '/api/v1/sheets/' + workbook
const roomBook = '/api/v1/sheets/' + roomWorkbook
const evidence = []
mkdirSync(output, { recursive: true })
const browser = await chromium.launch({ headless: true })
const editor = page => page.locator('.ProseMirror[contenteditable=true]')
const button = (page, name) => page.getByRole('button', { name, exact: true })
async function until(read, done) {
  const deadline = performance.now() + 90000
  while (performance.now() < deadline) {
    const result = await read()
    if (done(result)) return result
    await delay(350)
  }
  assert.fail('Timed out waiting for the live workspace')
}
async function revoke(page, id) {
  await page.goto(origin + '/drive/files?drive=' + drive + '&node=' + id)
  await page.getByText('Управление доступом', { exact: true }).click()
  const changed = page.waitForResponse(response => response.request().method() === 'DELETE'
    && new URL(response.url()).pathname.includes('/nodes/' + id + '/grants/'))
  await button(page, 'Revoke org_user#' + actor).click()
  assert.ok((await changed).ok())
}

try {
  const first = await browser.newContext({ storageState: fixture('WRITER_STATE') })
  const second = await browser.newContext({ storageState: fixture('SECOND_STATE') })
  const manager = await browser.newContext({ storageState: fixture('MANAGER_STATE') })
  const page = await first.newPage()
  const direct = await first.newPage()
  const colleague = await second.newPage()
  const admin = await manager.newPage()

  // Use the isolated runner's writer API context, including its selected company and role.
  const headers = JSON.parse(fixture('WRITER_API_HEADERS'))
  page.on('request', req => {
    if (req.url().startsWith(origin + '/api/v1/')) {
      const auth = req.headers()['authorization']
      if (auth && auth.startsWith('Bearer ')) headers.Authorization = auth
    }
  })
  async function freshAuth() {
    const auth = headers.Authorization
    if (!auth || !auth.startsWith('Bearer ')) return
    try {
      const payload = JSON.parse(Buffer.from(auth.slice(7).split('.')[1], 'base64url').toString('utf8'))
      if (typeof payload.exp !== 'number' || payload.exp > Date.now() / 1000 + 8) return
      const csrf = (await first.cookies(origin)).find(c => c.name === 'XSRF-TOKEN')
      if (!csrf) return
      const res = await first.request.fetch(origin + '/api/v1/auth/switch-account', {
        method: 'POST',
        headers: {
          Origin: origin,
          Referer: origin + '/login',
          Accept: 'application/json',
          'X-XSRF-TOKEN': decodeURIComponent(csrf.value),
          'Idempotency-Key': randomUUID(),
        },
        data: { account_id: payload.aud, company_id: headers['FlexCrm-Company-Id'] },
        maxRedirects: 0,
      })
      if (res.ok()) {
        const data = await res.json()
        if (data?.assertion) headers.Authorization = 'Bearer ' + data.assertion
      }
    } catch {
      // Offline or transient refresh failure: let the caller's request proceed normally.
    }
  }
  async function send(path, options = {}, expected = [200]) {
    await freshAuth()
    const url = new URL(path, origin)
    assert.equal(url.origin, origin)
    const result = await first.request.fetch(url.href, {
      ...options, headers: { ...headers, ...options.headers }, maxRedirects: 0,
    })
    evidence.push({
      path: url.pathname.replace(/[0-9a-f-]{36}/g, '{id}'),
      status: result.status(), operation: options.headers?.['Idempotency-Key'] ?? result.headers()['x-request-id'] ?? null,
    })
    assert.ok(expected.includes(result.status()), 'Unexpected status ' + result.status() + ' for ' + evidence.at(-1).path)
    return result
  }
  const state = async (suffix = '') => {
    const result = await send(docs + '/revision-state' + suffix)
    assert.match(result.headers()['cache-control'], /no-store/)
    return result.json()
  }
  const snapshot = await state('?revisionId=' + pin)
  assert.equal(snapshot.mode, 'pin')
  assert.equal(snapshot.pin.revisionId, pin)
  assert.ok(!snapshot.capabilities.includes('redact'))
  const start = await state()
  assert.equal(start.mode, 'head')
  assert.equal(start.pin, null)
  await page.goto(origin + '/drive/documents')
  const trigger = page.locator('[data-document="' + doc + '"]')
  await trigger.click()
  await editor(page).waitFor()
  await page.keyboard.press('Escape')
  await until(() => trigger.evaluate(el => document.activeElement === el), Boolean)
  await page.screenshot({ path: output + '/before.png' })
  await trigger.click()
  for (const tab of [direct, colleague]) await tab.goto(origin + '/doc/' + doc)
  for (const tab of [page, direct, colleague]) await editor(tab).waitFor()

  const anchor = 'anchor-' + randomUUID()
  const right = 'tail-' + randomUUID()
  await editor(page).press('Control+Home')
  await page.keyboard.insertText(anchor + ' ')
  await editor(colleague).getByText(anchor, { exact: false }).first().waitFor()
  await editor(colleague).press('Control+End')
  await colleague.keyboard.insertText(' ' + right)
  await until(() => editor(page).innerText(), text => text.includes(right))
  await editor(page).press('Control+Home')
  for (let n = 0; n < anchor.length; n++) await page.keyboard.press('Shift+ArrowRight')
  await page.keyboard.press('Control+Alt+m')
  await page.getByRole('textbox', { name: 'Комментарий' }).fill('Проверить фрагмент')
  await button(page, 'Отправить').click()
  const quote = page.locator('article .quote').filter({ hasText: anchor })
  await quote.waitFor()
  await first.setOffline(true)
  for (const tab of [page, direct]) {
    await tab.getByText(/Нет соединения|Подключение…|Правки не сохранены/).first().waitFor()
  }
  await first.setOffline(false)
  await editor(page).waitFor()
  await quote.waitFor()
  assert.ok(!(await quote.innerText()).includes('недоступен'))
  await until(() => editor(direct).innerText(), text => text.includes(anchor) && text.includes(right))
  const head = await until(() => state(), current => current.version > start.version
    && current.head.revisionId && current.head.revisionId !== start.head.revisionId)
  const preserved = await state('?revisionId=' + pin)
  assert.deepEqual(preserved.pin, snapshot.pin)
  assert.equal(preserved.head.revisionId, head.head.revisionId)
  evidence.push({ headVersion: head.version, pinVersion: preserved.version })

  const range = book + '/projection?' + new URLSearchParams({ sheet_id: sheet, range: 'A1', limit: '1' })
  const project = async () => (await (await send(range)).json()).data
  const catalog = await project()
  const tag = '"' + workbook + '.' + catalog.marker.generation + '.' + catalog.marker.position + '"'
  assert.deepEqual(Object.keys(catalog.pv).sort(), ['drive', 'global', 'node', 'subject'])
  assert.ok(Array.isArray(catalog.ranges))
  assert.equal(catalog.ranges[0]?.cells?.[0]?.literal ?? null, null)
  const ticket = { method: 'POST', data: {} }
  await send(roomBook + '/collab-token', ticket, [201])
  const operation = randomUUID()
  const command = {
    method: 'POST', headers: { 'Idempotency-Key': operation, 'If-Match': tag },
    data: {
      command_id: operation, policy: 'exact_base', expected_generation: catalog.marker.generation, pv: catalog.pv,
      commands: [{ kind: 'set_number', sheet_id: sheet, row: 1, column: 1, expected: null, value: 42 }],
    },
  }
  const commit = async () => (await (await send(book + '/commands', command, [200, 202])).json()).data
  const receipt = await until(commit, item => item.state === 'committed')
  assert.equal(receipt.state, 'committed')
  assert.ok(receipt.receipt_id)
  assert.equal(receipt.marker.position, catalog.marker.position + 1)
  assert.deepEqual(await commit(), receipt)
  const latest = await until(project, data => data.marker.position === receipt.marker.position)
  assert.equal(latest.marker.position, receipt.marker.position)
  const result = latest.ranges
  assert.equal(result[0].cells.length, 1)
  assert.equal(result[0].cells[0].literal, 42)
  evidence.push({ operation, receipt: receipt.receipt_id, version: latest.marker.position })
  await revoke(admin, workbook)
  await send(range, {}, [403, 404])
  await send(book + '/commands', command, [403, 404])
  if (roomWorkbook !== workbook) await revoke(admin, roomWorkbook)
  await send(roomBook + '/collab-token', ticket, [403, 404])

  const exportRequest = { method: 'POST', data: {}, headers: { 'Idempotency-Key': randomUUID() } }
  const queued = (await (await send(docs + '/docx/export', exportRequest, [202])).json()).data
  assert.match(queued.id, /^[0-9a-f-]{36}$/)
  const job = docs + '/docx/jobs/' + queued.id
  await until(async () => (await (await send(job)).json()).data, result => result.state === 'completed')
  await first.setOffline(true)
  await revoke(admin, doc)
  await first.setOffline(false)
  await send(job + '/artifact', {}, [403, 404])
  await send(docs + '/revision-state?revisionId=' + pin, {}, [403, 404])
  for (const tab of [page, direct]) {
    await tab.locator('.ProseMirror').waitFor({ state: 'detached', timeout: 60000 })
    assert.ok(!(await tab.locator('body').innerText()).includes(anchor))
    assert.equal(await tab.getByText('Проверить фрагмент').count(), 0)
  }
  await page.screenshot({ path: output + '/revoked.png' })
} finally {
  writeFileSync(output + '/operations.json', JSON.stringify(evidence, null, 2) + '\n')
  await browser.close()
}
