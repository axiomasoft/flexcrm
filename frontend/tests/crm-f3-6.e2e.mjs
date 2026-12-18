import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { mkdir, readFile, realpath, writeFile } from 'node:fs/promises'
import { join, relative, resolve } from 'node:path'
import { chromium } from 'playwright'

const {
  CRM_TEST_BASE_URL: origin, CRM_TEST_MODE: mode, CRM_FIXTURE_MANIFEST: manifest,
  FLEXCRM_TEST_RUN_ID: run, FLEXCRM_PROFILE: profile, CRM_EVIDENCE_DIR: evidence,
} = process.env
assert.equal(profile, 'm1-mvp')
assert.equal(mode, 'local')
assert.match(origin, /^http:\/\/127\.0\.0\.1:[1-9]\d*$/)
assert.match(run, /^[a-f0-9]{8}$/)
const data = JSON.parse(await readFile(manifest, 'utf8'))
assert.equal(data.synthetic, true)
assert.equal(data.environment, 'testing')
assert.equal(data.run_id, run)
assert.equal(data.origins.local, origin)
const { actor, company, otherCompany, account, task, notification, revokedNotification } = data.notifications
assert.match(actor.email, /^[^@]+@s06\.test$/)
for (const id of [actor.uid, actor.role, company, otherCompany, account, task, notification, revokedNotification])
  assert.match(id, /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/)
assert.notEqual(company, otherCompany)
assert.notEqual(notification, revokedNotification)
await mkdir(evidence, { recursive: true })
assert.ok(relative(resolve(import.meta.dirname, '../..'), await realpath(evidence)).startsWith('../'))

const api = '/api/v1/'
const browser = await chromium.launch()
const observations = []
let context

try {
  context = await browser.newContext({ baseURL: origin, viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' })
  context.setDefaultTimeout(15000)
  const headers = { Origin: origin, Referer: origin + '/login', Accept: 'application/json' }
  assert.equal((await context.request.get('/sanctum/csrf-cookie', { headers, maxRedirects: 0 })).status(), 204)
  async function auth(action, payload) {
    const csrf = (await context.cookies(origin)).find(({ name }) => name === 'XSRF-TOKEN')
    assert.ok(csrf)
    const response = await context.request.post(api + 'auth/' + action, {
      headers: { ...headers, 'X-XSRF-TOKEN': decodeURIComponent(csrf.value), 'Idempotency-Key': randomUUID() },
      data: payload, maxRedirects: 0,
    })
    assert.equal(response.status(), 200)
    return response.json()
  }
  assert.equal((await auth('login', {
    email: actor.email, password: actor.password, device_name: 'S06 F3.6',
  })).identity_id, actor.uid)
  const selected = await auth('switch-account', { account_id: account, company_id: company })
  assert.equal(selected.company_id, company)

  const page = await context.newPage()
  const errors = []
  page.on('pageerror', error => errors.push(error.message))
  const preferences = '/api/v1/notifications/preferences'
  const responseFor = (path, method) => page.waitForResponse(response => new URL(response.url()).pathname === path && response.request().method() === method)
  const initial = responseFor(preferences, 'GET')
  await page.goto('/work/tasks?' + new URLSearchParams({workspace: account, company, notifications:'1', 'notification-settings':'1'}))
  const versions = []
  async function readMatrix(response) {
    assert.equal(response.status(), 200)
    const { items, matrixVersion } = await response.json()
    assert.match(matrixVersion, /^"notification-policy-v3-[0-9a-f]{64}"$/)
    assert.equal(response.headers()['content-encoding'], 'gzip')
    assert.equal(response.headers().etag, 'W/' + matrixVersion)
    assert(!items.some(item => item.category.startsWith('sub_')))
    versions.push({ version: matrixVersion, etag: response.headers().etag, encoding: 'gzip' })
    return { items, matrixVersion }
  }
  const initialMatrix = await readMatrix(await initial)
  const matrix = page.getByRole('region', { name: 'Настройки уведомлений' })
  await matrix.waitFor()
  await matrix.getByText('Канал недоступен').first().waitFor()
  await page.screenshot({path: join(evidence, 'matrix-before.png')})
  await matrix.getByRole('checkbox', {name:'Включить'}).check()
  await matrix.getByLabel('С', {exact:true}).fill('22:00')
  await matrix.getByLabel('До', {exact:true}).fill('07:00')
  await matrix.getByRole('button', {name:'Предпросмотр и сохранить'}).click()
  const confirmation = matrix.getByRole('region', {name:'Подтвердить изменения'})
  await confirmation.waitFor()
  const entries = confirmation.getByRole('listitem')
  assert.equal(await entries.count(), 1)
  assert.match(await entries.first().textContent(), /tasks · in_app · .*Тихие часы 22:00–07:00/)
  const save = responseFor(preferences, 'PUT')
  await matrix.getByRole('button', {name:'Подтвердить'}).click()
  const saved = await save
  assert.equal(saved.status(), 200)
  assert.ok(saved.headers().etag)
  await matrix.getByText('Настройки сохранены.').waitFor()
  const first = await readMatrix(saved)
  const quiet = { timezone: await matrix.getByLabel('Часовой пояс').inputValue(), start_minute: 1320, end_minute: 420 }
  const firstChange = { category: 'tasks', channel: 'in_app', mode: 'instant', quiet_hours_json: quiet }
  function checkCommand(response, expectedVersion, change) {
    const request = response.request()
    assert.equal(request.headers()['if-match'], expectedVersion)
    assert.deepEqual(request.postDataJSON(), { expectedVersion, changes: [change] })
    const key = request.headers()['idempotency-key']
    assert.ok(key)
    return key
  }
  const firstKey = checkCommand(saved, initialMatrix.matrixVersion, firstChange)
  assert.notEqual(first.matrixVersion, initialMatrix.matrixVersion)
  assert.deepEqual(first.items.find(row => row.category === 'tasks').quiet_hours_json, quiet)
  await page.screenshot({path: join(evidence, 'matrix-after.png')})

  await matrix.getByRole('button', { name: 'Расширенный', exact: true }).click()
  assert(await matrix.getByLabel('security: В системе', { exact: true }).isDisabled())
  assert(await matrix.getByLabel('tasks: SMS', { exact: true }).isDisabled())
  const frequency = matrix.getByLabel('task.assigned: В системе', { exact: true })
  await frequency.selectOption('hourly')
  await matrix.getByRole('button', {name:'Предпросмотр и сохранить'}).click()
  await confirmation.waitFor()
  assert.equal(await entries.count(), 1)
  assert.equal((await entries.first().innerText()).trim(), 'task.assigned · in_app · Раз в час')
  const [updated] = await Promise.all([
    responseFor(preferences, 'PUT'),
    confirmation.getByRole('button', { name: 'Подтвердить', exact: true }).click(),
  ])
  const secondChange = { category: 'task.assigned', channel: 'in_app', mode: 'hourly' }
  const secondKey = checkCommand(updated, first.matrixVersion, secondChange)
  assert.notEqual(firstKey, secondKey)
  const second = await readMatrix(updated)
  assert.notEqual(second.matrixVersion, first.matrixVersion)
  assert.deepEqual(second.items.find(row => row.category === 'tasks').quiet_hours_json, quiet)
  assert.equal(second.items.find(row => row.category === 'task.assigned').channel_modes.in_app, 'hourly')
  await confirmation.waitFor({ state: 'hidden' })
  await page.screenshot({ path: join(evidence, 'matrix-frequency.png') })

  const scoped = { ...headers, Authorization: 'Bearer ' + selected.assertion,
    'FlexCrm-Company-Id': company, 'FlexCrm-Active-Role': actor.role }
  const csrf = (await context.cookies(origin)).find(({ name }) => name === 'XSRF-TOKEN')
  assert.ok(csrf)
  const command = (version, key, change) => context.request.put(preferences, {
    headers: { ...scoped, 'X-XSRF-TOKEN': decodeURIComponent(csrf.value), 'If-Match': version, 'Idempotency-Key': key },
    data: { expectedVersion: version, changes: [change] }, maxRedirects: 0,
  })
  const replay = await command(first.matrixVersion, secondKey, secondChange)
  assert.equal(replay.status(), 200)
  assert.deepEqual(await replay.json(), second)
  const refusals = []
  for (const version of [updated.headers().etag, first.matrixVersion]) {
    const denied = await command(version, randomUUID(), { ...secondChange, mode: 'off' })
    assert.equal(denied.status(), 409)
    assert.equal((await denied.json()).code, 'notifications.preference_conflict')
    refusals.push({ version, status: denied.status() })
  }
  await writeFile(join(evidence, 'matrix-versions.json'), JSON.stringify({
    versions, changes: [firstChange, secondChange], keys: [firstKey, secondKey], replay: replay.status(), refusals,
  }, null, 2))
  let testPosts = 0
  page.on('request', request => {
    if (new URL(request.url()).pathname === preferences + '/test' && request.method() === 'POST') testPosts++
  })
  let releaseStatus
  const heldStatus = new Promise(resolve => { releaseStatus = resolve })
  const statusPath = '**/api/v1/notifications/preferences/tests/*'
  await page.route(statusPath, async route => {
    await heldStatus
    await route.continue()
  })
  const synthetic = responseFor(preferences + '/test', 'POST')
  await matrix.getByRole('button',{name:'Тестовая доставка'}).click()
  const queued = await synthetic
  assert.equal(queued.status(), 202)
  const operation = await queued.json()
  assert.equal(operation.state, 'queued')
  await matrix.getByRole('button',{name:'Тестовая доставка',disabled:true}).waitFor()
  releaseStatus()
  await matrix.getByText('Доставлено (тест)').waitFor()
  await page.unroute(statusPath)
  await matrix.getByRole('button',{name:'Тестовая доставка',disabled:false}).waitFor()
  assert.equal(testPosts, 1)
  observations.push({operationId: operation.operationId, state: 'delivered', etag: updated.headers().etag})
  await matrix.getByRole('button',{name:'Сбросить настройки'}).click()
  await confirmation.getByText('Сбросить тихие часы', { exact: false }).waitFor()
  await matrix.getByRole('button',{name:'Отмена'}).click()
  const afterCancel = await context.request.get(preferences, { headers: scoped, maxRedirects: 0 })
  assert.equal(afterCancel.status(), 200)
  assert.deepEqual(await afterCancel.json(), second)
  await page.keyboard.press('Escape')
  await page.getByRole('button',{name:'Настройки', exact:true}).waitFor()
  assert.equal(await page.getByRole('button',{name:'Настройки',exact:true}).evaluate(el => el === document.activeElement), true)
  const [reopened] = await Promise.all([
    responseFor(preferences, 'GET'),
    page.getByRole('button', {name:'Настройки', exact:true}).click(),
  ])
  assert.deepEqual(await reopened.json(), second)
  await matrix.waitFor()
  const send = matrix.getByRole('button', { name: 'Тестовая доставка', exact: true })
  const attempts = []
  const polls = []
  // Drop only the response after the real request has reached the isolated application.
  await page.route('**' + preferences + '/test', async route => {
    const request = route.request()
    const response = await route.fetch({ maxRedirects: 0 })
    assert.equal(response.status(), 202)
    const { operationId, state } = await response.json()
    assert.equal(state, 'queued')
    attempts.push({ operationId, key: await request.headerValue('Idempotency-Key'), data: request.postDataJSON() })
    if (attempts.length === 1) return route.abort('failed')
    await route.fulfill({ response })
  })
  await page.route(statusPath, async route => {
    const response = await route.fetch({ maxRedirects: 0 })
    assert.equal(response.status(), 200)
    assert.deepEqual(await response.json(), { state: 'delivered' })
    polls.push(new URL(route.request().url()).pathname)
    if (polls.length === 1) return route.abort('failed')
    await route.fulfill({ response })
  })
  await send.click()
  await matrix.getByText('Не удалось начать тестовую доставку.', { exact: false }).first().waitFor()
  await send.click()
  const check = matrix.getByRole('button', { name: 'Проверить статус', exact: true })
  await check.waitFor()
  assert(await send.isDisabled())
  await check.click()
  await matrix.getByText('Доставлено (тест)').waitFor()
  assert.equal(attempts.length, 2)
  assert.equal(testPosts, 3)
  assert.deepEqual(attempts[0], attempts[1])
  const { operationId, key } = attempts[0]
  assert.ok(key && operationId)
  assert.notEqual(operationId, operation.operationId)
  assert.deepEqual(polls, [preferences + '/tests/' + operationId, preferences + '/tests/' + operationId])
  const peer = await context.request.get(polls[0], {
    headers: { ...scoped, 'FlexCrm-Company-Id': otherCompany }, maxRedirects: 0,
  })
  assert.equal(peer.status(), 404)
  assert(!(await peer.text()).includes(operationId))
  await writeFile(join(evidence, 'retry.json'), JSON.stringify({
    operationId, key, sameKey: true, postCount: attempts.length, polls: polls.length, otherCompany: peer.status(),
  }, null, 2))
  assert.deepEqual(errors, [])
  await writeFile(join(evidence,'observations.json'),JSON.stringify(observations,null,2))
} finally {
  await context?.close()
  await browser.close()
}
