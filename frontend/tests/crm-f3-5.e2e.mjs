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
const inbox = api + 'notifications'
const workspace = api + 'ui/workspace/'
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
    email: actor.email, password: actor.password, device_name: 'S06 F3.5',
  })).identity_id, actor.uid)
  assert.equal((await auth('switch-account', { account_id: account, company_id: company })).company_id, company)

  const page = await context.newPage()
  const errors = []
  const legacy = []
  page.on('request', request => {
    if (new URL(request.url()).pathname === workspace + 'transition') legacy.push(request.method())
  })
  page.on('pageerror', (error) => errors.push(error.name))
  const selector = (id) => page.locator(`[data-notification-id="${id}"]`)
  const responseFor = (path, method = 'GET', selected = company) => page.waitForResponse((response) =>
    new URL(response.url()).pathname === path &&
      response.request().method() === method &&
      response.request().headers()['flexcrm-company-id'] === selected,
  )
  const screen = (selected, show = true) => '/work/tasks?' + new URLSearchParams({
    workspace: account, company: selected, ...(show ? { notifications: '1' } : {}),
  })
  const readable = responseFor(inbox)
  await page.goto(screen(company))
  const initial = await readable
  assert.equal(initial.status(), 200)
  const start = await initial.json()
  assert.ok(start.unread_count >= 2)
  assert.equal(start.items.find(({ id }) => id === notification)?.ref?.id, task)
  const review = start.items.find(({ id }) => id === notification).review
  assert.ok(Number.isSafeInteger(review?.version) && review.version > 0)
  assert.ok(Number.isSafeInteger(review.attemptNo) && review.attemptNo > 0)
  assert.deepEqual(Object.keys(review).sort(), ['attemptNo', 'version'])
  const hidden = start.items.find(({ id }) => id === revokedNotification)
  assert.equal(hidden?.status, 'neutral')
  assert.deepEqual(Object.keys(hidden).sort(), ['created_at', 'id', 'read_at', 'status'])
  await selector(notification).waitFor()
  await selector(revokedNotification).getByText('Источник уведомления недоступен').waitFor()
  assert.equal(await selector(revokedNotification).getByRole('button').count(), 0)
  for (const id of [notification, revokedNotification]) {
    const item = start.items.find(row => row.id === id)
    assert.equal(item.read_at, null)
    assert.ok(Number.isFinite(Date.parse(item.created_at)))
    const time = selector(id).locator('time')
    await time.waitFor({ state: 'visible' })
    assert.equal(await time.getAttribute('datetime'), item.created_at)
    const expectedTime = await page.evaluate(value => new Date(value).toLocaleString('ru-RU', {
      hour: '2-digit', minute: '2-digit',
    }), item.created_at)
    assert.ok((await time.innerText()).includes(expectedTime))
  }
  await page.screenshot({ path: join(evidence, 'notification-center-before.png'), animations: 'disabled' })
  const failedRoute = '**/api/v1/notifications/read-all'
  const failReadAll = (route) => route.fulfill({ status: 503, json: { code: 'test_dependency_unavailable' } })
  await page.route(failedRoute, failReadAll)
  const failure = responseFor(inbox + '/read-all', 'POST')
  await page.getByRole('button', { name: 'Прочитать все' }).click()
  assert.equal((await failure).status(), 503)
  await page.getByText('Не удалось выполнить действие. Повторите попытку.', { exact: true }).waitFor()
  await page.unroute(failedRoute, failReadAll)
  observations.push({ rollback: 'read-all', status: 503, unread: start.unread_count })
  observations.push({ initial: { available: notification, neutral: revokedNotification, unread: start.unread_count } })

  const { authorization } = initial.request().headers()
  assert.ok(authorization.startsWith('Bearer '))
  const scopedHeaders = { ...headers, Authorization: authorization, 'FlexCrm-Company-Id': company, 'FlexCrm-Active-Role': actor.role }
  const taskStatus = async () => {
    const csrf = (await context.cookies(origin)).find(({ name }) => name === 'XSRF-TOKEN')
    assert.ok(csrf)
    const response = await context.request.post(workspace + 'view', {
      headers: { ...scopedHeaders, 'X-XSRF-TOKEN': decodeURIComponent(csrf.value), 'Idempotency-Key': randomUUID() },
      data: { view: 'task', id: task }, maxRedirects: 0,
    })
    assert.equal(response.status(), 200)
    return (await response.json()).tasks.find(({ id }) => id === task)?.status
  }
  assert.equal(await taskStatus(), 'review')

  await page.keyboard.press('Escape')
  const bell = page.getByRole('button', { name: 'Уведомления', exact: true })
  await page.waitForFunction(() => document.activeElement?.hasAttribute('data-notification-bell'))
  assert.equal(await bell.getAttribute('aria-expanded'), 'false')
  const center = page.getByRole('region', { name: 'Центр уведомлений' })
  await center.waitFor({ state: 'hidden' })
  const reopened = responseFor(inbox)
  await bell.click()
  const fresh = await reopened
  assert.equal(fresh.status(), 200)
  assert.equal((await fresh.json()).unread_count, start.unread_count)
  await page.locator('section[aria-label="Центр уведомлений"][aria-busy="false"]').waitFor({ state: 'visible' })

  const checkOpen = responseFor(inbox + '/' + notification + '/open')
  await selector(notification).getByRole('button', { name: 'Открыть задачу' }).click()
  assert.equal((await checkOpen).status(), 200)
  const taskDialog = page.getByRole('dialog', { name: 'Задача' })
  await taskDialog.waitFor()
  await page.keyboard.press('Escape')
  await selector(notification).waitFor()

  const read = responseFor(inbox + '/' + notification + '/read', 'POST')
  await selector(notification).getByRole('button', { name: 'Отметить прочитанным' }).click()
  const receipt = await read
  assert.equal(receipt.status(), 200)
  assert.deepEqual(await receipt.json(), { updated: 1 })
  assert.equal(await taskStatus(), 'review')
  observations.push({ read: notification, taskStatus: 'review' })

  const ownerPath = api + 'tasks/' + task
  const historyPath = ownerPath + '/result-attempts'
  const detailPath = api + 'tasks/tasks/' + task
  const history = async () => {
    const response = await context.request.get(historyPath, { headers: scopedHeaders, maxRedirects: 0 })
    assert.equal(response.status(), 200)
    return (await response.json()).items.map(({ attemptNo, reviewState }) => ({ attemptNo, reviewState }))
  }
  const pending = [{ attemptNo: review.attemptNo, reviewState: 'pending' }]
  assert.deepEqual(await history(), pending)
  const accept = selector(notification).getByRole('button', { name: 'Принять' })
  if (process.env.CRM_F35_QUICK_DISABLED === '1') {
    assert.equal(await accept.count(), 0)
    assert.equal(await taskStatus(), 'review')
    assert.deepEqual(await history(), pending)
    observations.push({ rollback: 'quick-action-disabled', task, review, state: 'review' })
  } else {
    await accept.waitFor({ state: 'visible' })
    const [opened, detail, attempts, decision] = await Promise.all([
      responseFor(inbox + '/' + notification + '/open'),
      responseFor(detailPath),
      responseFor(historyPath),
      responseFor(ownerPath + '/accept', 'POST'),
      accept.click(),
    ])
    for (const response of [opened, detail, attempts, decision]) {
      assert.equal(response.status(), 200)
      assert.equal(response.request().headers()['flexcrm-active-role'], actor.role)
    }
    assert.deepEqual((await opened.json()).review, review)
    const { data: current } = await detail.json()
    assert.equal(current.id, task)
    assert.equal(current.version, review.version)
    assert.ok(current.actions.includes('accept'))
    const [latest] = (await attempts.json()).items
    assert.equal(latest.attemptNo, review.attemptNo)
    assert.equal(latest.reviewState, 'pending')
    const key = await decision.request().headerValue('idempotency-key')
    assert.ok(key)
    assert.deepEqual(decision.request().postDataJSON(), review)
    const { data: accepted } = await decision.json()
    assert.equal(accepted.id, task)
    assert.equal(accepted.attemptNo, review.attemptNo)
    assert.equal(accepted.reviewState, 'accepted')
    assert.deepEqual(await history(), [{ attemptNo: review.attemptNo, reviewState: 'accepted' }])
    assert.equal(await taskStatus(), 'done')
    await page.getByText('Задача принята.', { exact: true }).waitFor()
    observations.push({ command: 'accept', task, review, key, state: 'done' })
  }

  const filtered = page.waitForResponse((response) => {
    const url = new URL(response.url())
    return url.pathname === inbox && url.searchParams.get('source') === 'tasks'
  })
  await page.getByRole('combobox', { name: 'Источник', exact: true }).selectOption('tasks')
  const filteredResponse = await filtered
  assert.equal(filteredResponse.status(), 200)
  assert.ok((await filteredResponse.json()).items.every((item) => item.status === 'neutral' || item.source === 'tasks'))
  const other = responseFor(inbox, 'GET', otherCompany)
  await page.goto(screen(otherCompany))
  const otherResponse = await other
  assert.equal(otherResponse.status(), 200)
  assert.ok(!(await otherResponse.json()).items.some(({ id }) => [notification, revokedNotification].includes(id)))
  assert.deepEqual(errors, [])
  assert.deepEqual(legacy, [])
  await page.goto(screen(company))
  await selector(notification).waitFor()
  await page.screenshot({ path: join(evidence, 'notification-center-after.png'), animations: 'disabled' })
  await writeFile(join(evidence, 'notification-operations.json'), JSON.stringify(observations, null, 2) + '\n')
} finally {
  await context?.close()
  await browser.close()
}
