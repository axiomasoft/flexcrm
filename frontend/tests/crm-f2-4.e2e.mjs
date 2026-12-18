import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { mkdir, readFile, realpath, writeFile } from 'node:fs/promises'
import { join, relative, resolve } from 'node:path'
import { chromium } from 'playwright'

const { CRM_TEST_BASE_URL: origin, CRM_FIXTURE_MANIFEST: manifest, FLEXCRM_TEST_RUN_ID: run,
  FLEXCRM_PROFILE: profile, CRM_EVIDENCE_DIR: output } = process.env
assert.equal(profile, 'm1-mvp')
assert.match(origin ?? '', /^http:\/\/127\.0\.0\.1:[1-9]\d*$/)
assert.match(run ?? '', /^[a-f0-9]{8}$/)
const fixture = JSON.parse(await readFile(manifest, 'utf8'))
assert.equal(fixture.synthetic, true)
assert.equal(fixture.environment, 'testing')
assert.equal(fixture.run_id, run)
assert.equal(fixture.origins.local, origin)
const scenario = fixture.tasks
assert.ok(scenario, 'Missing the live task review fixture')
const { account, company, id, ready, assignee, author, observer } = scenario
assert.notEqual(ready, id)
for (const value of [account, company, id, ready]) assert.match(value, /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/)
assert.equal(new Set([assignee, author, observer].map((person) => fixture.actors[person.actor].uid)).size, 3)
const taskURL = '/work/tasks?' + new URLSearchParams({ workspace: account, company, task: id })
const route = '/api/v1/tasks/' + id
const stage = process.env.CRM_F24_STAGE ?? 'candidate'
assert.ok(['candidate', 'rollback'].includes(stage))
await mkdir(output, { recursive: true })
assert.ok(relative(resolve(import.meta.dirname, '../..'), await realpath(output)).startsWith('../'))
const api = '/api/v1/'
const browser = await chromium.launch()
const evidence = { run, stage, attempts: [], denied: [] }

async function login(actor, expectedRole) {
  assert.match(actor.email, /^[^@]+@s06\.test$/)
  const context = await browser.newContext({ baseURL: origin, viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' })
  context.setDefaultTimeout(15000)
  const headers = { Origin: origin, Referer: origin + '/login', Accept: 'application/json' }
  assert.equal((await context.request.get('/sanctum/csrf-cookie', { headers, maxRedirects: 0 })).status(), 204)
  async function post(name, data) {
    const cookie = (await context.cookies(origin)).find((item) => item.name === 'XSRF-TOKEN')
    assert.ok(cookie)
    const response = await context.request.post(api + 'auth/' + name, {
      headers: { ...headers, 'X-XSRF-TOKEN': decodeURIComponent(cookie.value), 'Idempotency-Key': randomUUID() },
      data, maxRedirects: 0,
    })
    assert.equal(response.status(), 200, name)
    return response.json()
  }
  assert.equal((await post('login', { email: actor.email, password: actor.password, device_name: 'S06 F2.4' })).identity_id, actor.uid)
  assert.equal((await post('switch-account', { account_id: account, company_id: company })).company_id, company)
  const page = await context.newPage()
  const [bootstrap] = await Promise.all([
    page.waitForResponse((response) => new URL(response.url()).pathname === api + 'ui/bootstrap'
      && response.request().headers()['flexcrm-company-id'] === company),
    page.goto(taskURL),
  ])
  assert.equal(bootstrap.status(), 200)
  const state = await bootstrap.json()
  assert.equal(state.context.active_role_id, expectedRole)
  const authorization = await bootstrap.request().headerValue('authorization')
  assert.match(authorization, /^Bearer /)
  return { context, page, headers: { Accept: 'application/json', Authorization: authorization,
    'FlexCrm-Company-Id': company, 'FlexCrm-Active-Role': expectedRole } }
}

async function request(actor, path, status, method = 'GET', data, extra = {}) {
  const cookie = (await actor.context.cookies(origin)).find((item) => item.name === 'XSRF-TOKEN')
  const response = await actor.context.request.fetch(path, {
    method, data, maxRedirects: 0,
    headers: { ...actor.headers, Origin: origin, ...(method === 'GET' ? {} : {
      'X-XSRF-TOKEN': decodeURIComponent(cookie.value), 'Idempotency-Key': randomUUID(),
    }), ...extra },
  })
  assert.equal(response.status(), status, method + ' ' + path.split('?')[0])
  return status === 204 ? null : response.json()
}

async function open(person) {
  const session = await login(fixture.actors[person.actor], person.role)
  const panel = session.page.getByTestId('task-result')
  await panel.waitFor()
  return { ...session, panel }
}

function button(panel, name) {
  return panel.getByRole('button', { name, exact: true })
}

async function change(session, action, label) {
  const [response] = await Promise.all([
    session.page.waitForResponse((response) =>
      new URL(response.url()).pathname === route + '/' + action && response.request().method() === 'POST'),
    button(session.panel, label).click(),
  ])
  assert.equal(response.status(), 200)
  const { data } = await response.json()
  const key = await response.request().headerValue('idempotency-key')
  assert.ok(key)
  const { version, reviewState, attemptNo } = data
  evidence.attempts.push({ action, key, version, reviewState, attemptNo })
  return { data, key, body: response.request().postDataJSON() }
}

async function shot(session, name) {
  await session.panel.screenshot({ path: join(output, 'F2.4-' + name + '.png') })
}

try {
  if (stage === 'rollback') {
    // The F2.3 assets have no TaskResult panel. Verify the old reader against the expanded DB.
    const worker = await login(fixture.actors[assignee.actor], assignee.role)
    const { page } = worker
    const details = async (task) => (await request(worker, api + 'tasks/tasks/' + task, 200)).data
    const accepted = await details(id)
    assert.equal(accepted.status, 'done')
    await page.getByRole('heading', { name: accepted.title, exact: true }).waitFor()
    const { items } = await request(worker, route + '/result-attempts', 200)
    assert.deepEqual(items.map(row => [row.attemptNo, row.reviewState, row.version]), [[2, 'accepted', 2], [1, 'returned', 2]])
    const available = await details(ready)
    assert.equal(available.status, 'in_progress')
    assert.equal(available.version, 2)
    await page.goto('/work/tasks?' + new URLSearchParams({ workspace: account, company, task: ready }))
    await page.getByRole('heading', { name: available.title, exact: true }).waitFor()
    assert.equal(await page.getByTestId('task-result').count(), 0)
    assert.equal(await button(page, 'Сдать результат').count(), 0)
    const path = api + 'tasks/' + ready + '/transition'
    const stale = await request(worker, path, 409, 'POST', { targetStatus: 'done', expectedVersion: available.version - 1 })
    const visitor = await login(fixture.actors[observer.actor], observer.role)
    const denied = await request(visitor, path, 403, 'POST', { targetStatus: 'done', expectedVersion: available.version })
    assert.ok(stale.error_code && denied.error_code)
    evidence.denied.push(stale.error_code, denied.error_code)
    assert.equal((await details(ready)).version, available.version)
    assert.deepEqual((await request(worker, route + '/result-attempts', 200)).items, items)
    evidence.attempts = items.map(({ attemptNo, reviewState, version }) => ({ attemptNo, reviewState, version }))
    await page.screenshot({ path: join(output, 'F2.4-rollback.png') })
  } else {
    const worker = await open(assignee)
    const draft = 'Черновик ' + run
    const reason = 'Добавить итоговую сумму'
    const url = 'https://example.test/totals/' + run
    await worker.panel.getByPlaceholder('Что выполнено?').fill(draft)
    await shot(worker, 'before')
    let lost
    await worker.page.route('**' + route + '/submit', async (intercept) => {
      const committed = await intercept.fetch({ maxRedirects: 0 })
      const key = await intercept.request().headerValue('idempotency-key')
      assert.equal(committed.status(), 200)
      assert.ok(key)
      lost = { key, body: intercept.request().postDataJSON(), data: (await committed.json()).data }
      await intercept.abort('failed')
    }, { times: 1 })
    await button(worker.panel, 'Сдать результат').click()
    const replay = await change(worker, 'submit', 'Повторить команду')
    assert.deepEqual(replay, lost)
    assert.equal(replay.data.attemptNo, 1)
    assert.equal(replay.data.reviewState, 'pending')
    const mismatch = await request(worker, route + '/submit', 409, 'POST',
      { ...replay.body, result: { text: 'Другой ответ' } }, { 'Idempotency-Key': replay.key })
    assert.equal(mismatch.error_code, 'idempotency_conflict')
    const stale = await request(worker, route + '/submit', 409, 'POST', replay.body)
    assert.equal(stale.error_code, 'stale_version')
    evidence.denied.push(mismatch.error_code, stale.error_code)

    const reviewer = await open(author)
    await reviewer.panel.getByText(draft, { exact: true }).waitFor()
    assert.equal(await button(reviewer.panel, 'Вернуть на доработку').isDisabled(), true)
    await reviewer.panel.getByPlaceholder('Что доработать?').fill(reason)
    assert.equal((await change(reviewer, 'reject', 'Вернуть на доработку')).data.reviewState, 'returned')
    const [first] = (await request(reviewer, route + '/result-attempts', 200)).items
    assert.equal(first.reason, reason)
    await worker.page.reload()
    await worker.panel.getByText(reason, { exact: false }).waitFor()
    await button(worker.panel, 'Ссылка').click()
    await worker.panel.getByPlaceholder('https://').fill(url)
    const second = await change(worker, 'submit', 'Сдать результат')
    assert.equal(second.data.attemptNo, 2)
    const visitor = await open(observer)
    await visitor.panel.locator('[data-attempt="2"]').waitFor()
    assert.equal(await button(visitor.panel, 'Принять').count(), 0)
    const filtered = await request(visitor, route + '/result-attempts', 200)
    assert.equal(filtered.items.length, 2)
    for (const row of filtered.items) {
      assert.ok(!('result' in row) && !('reason' in row))
    }
    const decision = { version: second.data.version, attemptNo: 2 }
    const denied = await request(visitor, route + '/accept', 403, 'POST', decision)
    evidence.denied.push(denied.error_code)
    await shot(visitor, 'observer')

    await reviewer.page.reload()
    await reviewer.panel.getByRole('link', { name: url }).waitFor()
    const accepted = await change(reviewer, 'accept', 'Принять')
    assert.equal(accepted.data.reviewState, 'accepted')
    assert.equal(accepted.data.status, 'done')
    await reviewer.panel.locator('[data-attempt="2"]').getByText('Принято', { exact: true }).waitFor()
    const final = await request(reviewer, route + '/result-attempts', 200)
    assert.equal(final.items.length, 2)
    assert.deepEqual(final.items[1], first)
    await shot(reviewer, 'after')
    await reviewer.page.keyboard.press('Escape')
    await reviewer.panel.waitFor({ state: 'hidden' })
    await reviewer.page.goto(taskURL)
    await reviewer.panel.locator('[data-attempt="1"]').getByText(draft, { exact: true }).waitFor()
  }
  await writeFile(join(output, 'F2.4-' + stage + '.json'), JSON.stringify(evidence, null, 2))
} finally {
  await browser.close()
}
