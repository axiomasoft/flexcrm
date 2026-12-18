import assert from 'node:assert/strict'
import { once } from 'node:events'
import { createHash } from 'node:crypto'
import { mkdirSync, writeFileSync } from 'node:fs'
import { chromium } from 'playwright'

// Disposable workspace. A one-revision file and a folder are siblings at the root.
// The actor manages both. The reader has only a direct grant on the file and
// a subtree grant on the destination's parent. Root access is item-only for them.
function fixture(name) {
  const value = process.env['FLEXCRM_F32_' + name]
  assert.ok(value, 'Missing isolated F3.2 input ' + name)
  return value
}
const origin = fixture('ORIGIN')
const artifact = fixture('ARTIFACTS')
const drive = fixture('DRIVE_ID')
const file = fixture('NODE_ID')
const folder = fixture('ANCESTOR_ID')
const destination = fixture('TARGET_ID')
const readerId = fixture('READER_ID')
const url = (node, revision) => {
  const result = new URL('/drive/files', origin)
  result.searchParams.set('drive', drive)
  result.searchParams.set('node', node)
  if (revision) result.searchParams.set('revision', revision)
  return result.href
}
mkdirSync(artifact, { recursive: true })
const browser = await chromium.launch({ headless: true })
const outcomes = []
const hash = value => createHash('sha256').update(value).digest('hex')
const button = (parent, name) => parent.getByRole('button', { name, exact: true })
function response(page, path, method = 'GET') {
  return page.waitForResponse(r => new URL(r.url()).pathname === path && r.request().method() === method)
}
// Rebuild the same multipart fields, allowing Chromium to choose a new boundary.
// The operation key and the original strong validator must survive the retry.
async function repeat(page, first, text) {
  const request = first.request()
  const url = new URL(request.url())
  assert.equal(url.origin, new URL(origin).origin)
  const headers = {}
  for (const field of ['authorization', 'flexcrm-company-id', 'flexcrm-active-role', 'if-match', 'idempotency-key']) {
    headers[field] = await request.headerValue(field)
    assert.ok(headers[field], 'Missing signed request field ' + field)
  }
  assert.match(headers['if-match'], /^"[^"]+"$/)
  return page.evaluate(async ({ path, headers, text }) => {
    const body = text === undefined ? undefined : new FormData()
    if (body) body.append('file', new File([text], 'revision.txt', { type: 'text/plain' }))
    const result = await fetch(path, {
      method: 'POST', credentials: 'include', redirect: 'error', body,
      headers: { ...headers, accept: 'application/json' },
    })
    const json = await result.json()
    return { status: result.status, code: json.error_code, data: json.data }
  }, { path: url.pathname, headers, text })
}

// Pause only the real response. Chromium sends the original multipart body unchanged.
async function interruptReceipt(page, path, text) {
  const session = await page.context().newCDPSession(page)
  const target = new URL(path, origin).href
  const matches = request => request.url() === target && request.method() === 'POST'
  try {
    await session.send('Fetch.enable', { patterns: [{ urlPattern: target, requestStage: 'Response' }] })
    const paused = once(session, 'Fetch.requestPaused', { signal: AbortSignal.timeout(30000) })
    const outgoing = page.waitForRequest(matches)
    await page.getByLabel('Добавить версию').setInputFiles({
      name: 'revision.txt', mimeType: 'text/plain', buffer: Buffer.from(text),
    })
    const request = await outgoing
    const [event] = await paused
    assert.equal(event.request.url, target)
    assert.equal(event.request.method, 'POST')
    assert.equal(event.responseStatusCode, 201)
    const { requestId } = event
    const payload = await session.send('Fetch.getResponseBody', { requestId })
    const receipt = JSON.parse(payload.base64Encoded ? Buffer.from(payload.body, 'base64').toString() : payload.body)
    const lost = page.waitForEvent('requestfailed', matches)
    await session.send('Fetch.failRequest', { requestId, errorReason: 'ConnectionReset' })
    assert.ok((await lost) === request)
    const key = await request.headerValue('idempotency-key')
    assert.ok(key)
    assert.match(await request.headerValue('content-type'), /^multipart\/form-data; boundary=/)
    return { status: event.responseStatusCode, key, etag: await request.headerValue('if-match'), data: receipt.data }
  } finally {
    await session.detach()
  }
}

async function revisionHistory(page, path, ids) {
  await page.reload()
  await page.locator('.inspector[aria-busy="false"]').waitFor()
  const listing = response(page, path)
  await page.getByText('История версий', { exact: true }).click()
  const result = await listing
  assert.equal(result.status(), 200)
  const { data, meta } = await result.json()
  assert.deepEqual(data.map(version => version.id), ids)
  assert.deepEqual(data.filter(version => version.is_head).map(version => version.id), [ids[0]])
  assert.equal(meta.next_cursor, null)
  await page.locator('.inspector[aria-busy="false"]').waitFor()
}

async function inspect(page, id, revision) {
  const result = response(page, '/api/v1/files/nodes/' + id + '/inspector')
  await page.goto(url(id, revision))
  return result
}
async function revoke(page) {
  const result = page.waitForResponse(r => r.request().method() === 'DELETE' && new URL(r.url()).pathname.includes('/grants/'))
  await page.getByText('Управление доступом', { exact: true }).click()
  await button(page, 'Revoke org_user#' + readerId).click()
  assert.ok((await result).ok())
}
try {
  const owner = await browser.newContext({ storageState: fixture('STORAGE_STATE') })
  const reader = await browser.newContext({ storageState: fixture('READER_STATE') })
  const page = await owner.newPage()
  const second = await owner.newPage()
  const recipient = await reader.newPage()
  for (const tab of [page, second, recipient]) {
    tab.on('response', r => {
      const path = new URL(r.url()).pathname
      if (!/^\/api\/(v1\/files\/nodes|vaulter\/v1)\//.test(path)) return
      outcomes.push({
        path: path.replace(/[0-9a-f-]{36}/g, '{id}'), status: r.status(), method: r.request().method(),
        operation: r.request().headers()['idempotency-key'] ?? r.headers()['x-request-id'] ?? null,
      })
    })
  }
  const first = await inspect(page, file)
  assert.equal(first.status(), 200)
  const { node, capabilities } = await first.json()
  assert.ok(!capabilities.includes('shares'))
  const history = page.getByText('История версий', { exact: true })
  await history.click()
  const original = node.file.revision_id
  const row = page.locator('[data-revision="' + original + '"]')
  await row.getByText(/Версия 1.*Текущая/).waitFor()
  await page.locator('.inspector[aria-busy="false"]').waitFor()
  await page.screenshot({ path: artifact + '/before.png' })
  const revisionPath = '/api/vaulter/v1/files/' + file + '/revisions'
  // One full 8 MiB Vault part and a non-empty tail in a single multipart request.
  const text = 'new isolated content\n' + 'revision bytes.\n'.repeat(524288)
  const created = await interruptReceipt(page, revisionPath, text)
  assert.equal(created.etag, node.etag)
  const version = created.data
  assert.equal(version.number, 2)
  assert.notEqual(version.id, original)
  assert.equal(version.size_bytes, Buffer.byteLength(text))
  assert.equal(version.sha256, hash(text))
  assert.notEqual(version.sha256, node.file.sha256)
  assert.equal(version.scan_status, 'clean')
  const retry = button(page, 'Повторить отправку')
  await retry.waitFor()
  assert.ok(await page.getByLabel('Добавить версию').isDisabled())
  assert.ok(await button(page, 'Отменить повтор').isVisible())
  await page.screenshot({ path: artifact + '/retry.png' })
  const repeated = response(page, revisionPath, 'POST')
  await retry.click()
  const replay = await repeated
  assert.equal(replay.status(), 201)
  assert.equal(await replay.request().headerValue('idempotency-key'), created.key)
  assert.equal(await replay.request().headerValue('if-match'), created.etag)
  assert.match(await replay.request().headerValue('content-type'), /^multipart\/form-data; boundary=/)
  const accepted = (await replay.json()).data
  assert.equal(accepted.id, version.id)
  assert.equal(accepted.sha256, version.sha256)
  await retry.waitFor({ state: 'hidden' })
  await page.getByText(/Версия 2.*Текущая/).waitFor()
  await page.locator('.inspector[aria-busy="false"]').waitFor()
  const conflict = await repeat(page, replay, 'N' + text.slice(1))
  assert.equal(conflict.status, 409)
  assert.equal(conflict.code, 'files.idempotency_key_conflict')
  await revisionHistory(page, revisionPath, [version.id, original])
  page.once('dialog', dialog => dialog.accept())
  const restored = response(page, revisionPath + '/' + original + '/restore', 'POST')
  await button(row, 'Восстановить версию').click()
  const result = await restored
  assert.ok(result.ok())
  const head = (await result.json()).data
  assert.equal(head.number, 3)
  assert.notEqual(head.id, original)
  assert.equal(head.sha256, node.file.sha256)
  await page.getByText(/Версия 3.*Текущая/).waitFor()
  await page.locator('.inspector[aria-busy="false"]').waitFor()
  const again = await repeat(page, result)
  assert.equal(again.status, 200)
  assert.equal(again.data.id, head.id)
  await revisionHistory(page, revisionPath, [head.id, version.id, original])
  await page.getByText(/Версия 3.*Текущая/).waitFor()
  writeFileSync(artifact + '/replay.json', JSON.stringify({
    versions: [original, version.id, head.id], size: version.size_bytes, distinctHashes: [node.file.sha256, version.sha256],
    upload: [created.status, replay.status()], lostResponse: true, retryKey: created.key,
    conflict: conflict.code, restore: [result.status(), again.status],
  }, null, 2))
  await page.screenshot({ path: artifact + '/restored.png' })
  await page.keyboard.press('Escape')
  await history.waitFor({ state: 'hidden' })
  assert.equal((await inspect(recipient, file, original)).status(), 200)
  const pinned = recipient.locator('[data-revision="' + original + '"]')
  await pinned.getByText(/По ссылке/).waitFor()
  const download = recipient.waitForEvent('download')
  await button(pinned, 'Скачать').click()
  const bytes = []
  for await (const chunk of await (await download).createReadStream()) bytes.push(chunk)
  assert.equal(hash(Buffer.concat(bytes)), node.file.sha256)

  assert.equal((await inspect(page, file)).status(), 200)
  const ancestor = (await (await inspect(second, folder)).json()).node
  const target = (await (await inspect(second, destination)).json()).node
  await inspect(second, folder)
  await button(page, 'Переместить').click()
  const picker = page.getByRole('dialog', { name: 'Choose a destination folder' })
  await picker.getByRole('option', { name: ancestor.name, exact: true }).click()
  await picker.getByRole('option', { name: target.name, exact: true }).click()
  await picker.getByText('Вложенных папок нет', { exact: true }).waitFor()
  await button(picker, 'Выбрать папку').click()
  const confirm = button(page, 'Подтвердить перемещение')
  await confirm.waitFor()
  await revoke(second)
  assert.equal((await (await inspect(second, destination)).json()).node.etag, target.etag)
  const refused = response(page, '/api/v1/files/nodes/' + file + '/move-confirmed', 'POST')
  await confirm.click()
  assert.equal((await refused).status(), 409)
  await button(page, 'Новый предпросмотр').waitFor()
  await page.screenshot({ path: artifact + '/stale-acl.png' })
  await revoke(page)
  // Read the original denial before the inspector cancels its request on teardown.
  const session = await reader.newCDPSession(recipient)
  const path = '/api/v1/files/nodes/' + file + '/inspector'
  try {
    await session.send('Fetch.enable', { patterns: [{ urlPattern: new URL(path, origin).href + '*', requestStage: 'Response' }] })
    const pending = once(session, 'Fetch.requestPaused', { signal: AbortSignal.timeout(30000) })
    const revoked = inspect(recipient, file, original)
    const [event] = await pending
    assert.equal(new URL(event.request.url).pathname, path)
    assert.equal(event.request.method, 'GET')
    assert.ok([403, 404].includes(event.responseStatusCode))
    const { requestId } = event
    const payload = await session.send('Fetch.getResponseBody', { requestId })
    const body = payload.base64Encoded ? Buffer.from(payload.body, 'base64').toString() : payload.body
    await session.send('Fetch.continueResponse', { requestId })
    assert.equal((await revoked).status(), event.responseStatusCode)
    assert.ok(body.length > 0 && !body.includes(node.name))
  } finally {
    await session.detach()
  }
  await recipient.getByText('Объект недоступен.', { exact: true }).waitFor()
  assert.ok(!(await recipient.content()).includes(node.name))
  await recipient.screenshot({ path: artifact + '/revoked.png' })
} finally {
  writeFileSync(artifact + '/operations.json', JSON.stringify(outcomes, null, 2))
  await browser.close()
}
