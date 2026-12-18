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
const scenario = fixture.messenger
assert.ok(scenario, 'Missing the live Messenger fixture')
const { account, company, role, operatorRole, member: memberKey, operator: operatorKey } = scenario
const member = fixture.actors[memberKey]
const operator = fixture.actors[operatorKey]
assert.notEqual(member.uid, operator.uid)
await mkdir(output, { recursive: true })
assert.ok(relative(resolve(import.meta.dirname, '../..'), await realpath(output)).startsWith('../'))
const api = '/api/v1/'
const channels = api + 'comms/channels'
const browser = await chromium.launch()
const evidence = { run, attempts: [], links: [], denied: [], navigation: [] }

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
  assert.equal((await post('login', { email: actor.email, password: actor.password, device_name: 'S06 F2.3' })).identity_id, actor.uid)
  assert.equal((await post('switch-account', { account_id: account, company_id: company })).company_id, company)
  const page = await context.newPage()
  const [bootstrap] = await Promise.all([
    page.waitForResponse((response) => new URL(response.url()).pathname === api + 'ui/bootstrap'
      && response.request().headers()['flexcrm-company-id'] === company),
    page.goto('/messenger?'+new URLSearchParams({ workspace: account, company })),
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
    headers: { ...actor.headers, ...extra, Origin: origin, ...(method === 'GET' ? {} : {
      'X-XSRF-TOKEN': decodeURIComponent(cookie.value), 'Idempotency-Key': randomUUID(),
    }) },
  })
  assert.equal(response.status(), status, method + ' ' + path.split('?')[0])
  return status === 204 ? null : response.json()
}

const taskRoot = api + 'tasks/tasks'
const createPath = taskRoot + '/from-source'
const stage = process.env.CRM_F23_STAGE ?? 'candidate'
assert.ok(['candidate', 'rollback'].includes(stage))

async function openActions(page, message) {
  const row = page.getByTestId('message-list').locator('[data-message-id="' + message + '"]')
  await row.scrollIntoViewIfNeeded()
  await row.locator('.chatom-message__bubble').hover()
  const summary = row.getByLabel('Действия с сообщением')
  if (!(await summary.evaluate((element) => element.parentElement.open))) await summary.click()
  return row
}

async function openLinks(page, message, path) {
  const row = await openActions(page, message)
  const [response] = await Promise.all([
    page.waitForResponse((response) => new URL(response.url()).pathname === path + '/task-links'),
    row.getByRole('button', { name: 'Связанные задачи', exact: true }).click(),
  ])
  assert.equal(response.status(), 200)
  return response.json()
}

async function sourcePosition(page, route, chat, message) {
  await page.waitForURL((url) => url.pathname === route && url.searchParams.get('chat') === chat
    && url.searchParams.get('message') === message && !url.searchParams.has('panels'))
  await page.waitForFunction((id) => {
    const list = document.querySelector('[data-testid="message-list"]')
    const row = list?.querySelector('[data-message-id="' + id + '"]')
    if (!row) return false
    const box = row.getBoundingClientRect()
    const frame = list.getBoundingClientRect()
    return box.height > 0 && box.top >= frame.top && box.bottom <= frame.bottom
  }, message)
}

async function taskLinks(page, message, path, id, title) {
  const { pathname, searchParams } = new URL(page.url())
  const chat = searchParams.get('chat')
  assert.ok(chat)
  assert.deepEqual(await openLinks(page, message, path), { data: [{ taskId: id }], next_cursor: null })
  evidence.links.push({ message, task: id })
  const history = []
  function record(frame) {
    if (frame !== page.mainFrame()) return
    const url = new URL(frame.url())
    const { pathname, searchParams } = url
    history.push({ pathname, chat: searchParams.get('chat'), message: searchParams.get('message'), panels: searchParams.get('panels') })
  }
  page.on('framenavigated', record)
  try {
    await page.getByRole('button', { name: 'Открыть задачу 1', exact: true }).click()
    await page.waitForURL((url) => url.searchParams.get('panels') === 'task:' + id)
    const heading = page.getByRole('heading', { name: title, exact: true })
    await heading.waitFor()
    await page.getByRole('button', { name: 'Исходное сообщение', exact: true }).waitFor()
    await page.keyboard.press('Escape')
    await heading.waitFor({ state: 'hidden' })
    await sourcePosition(page, pathname, chat, message)
    evidence.navigation.push({ chat, message, task: id, returned: true })
    assert.deepEqual(await openLinks(page, message, path), { data: [{ taskId: id }], next_cursor: null })
    await page.getByRole('button', { name: 'Открыть задачу 1', exact: true }).click()
    await page.waitForURL((url) => url.searchParams.get('panels') === 'task:' + id)
    await heading.waitFor()
    await page.getByRole('button', { name: 'Исходное сообщение', exact: true }).click()
    await heading.waitFor({ state: 'hidden' })
    await sourcePosition(page, pathname, chat, message)
    const states = history.filter((entry) => entry.pathname === pathname && entry.chat === chat && entry.message === message)
      .map((entry) => entry.panels).filter((value, index, list) => index === 0 || value !== list[index - 1])
    assert.deepEqual(states, [null, 'task:' + id, null, 'task:' + id, null])
  } finally {
    page.off('framenavigated', record)
    await writeFile(join(output, 'navigation-' + message + '.json'), JSON.stringify(history, null, 2) + '\n')
  }
}

async function hiddenTask(owner, url, channel, message, path, id, title, secret) {
  const reader = fixture.actors[scenario.reader]
  assert.ok(reader && reader.uid !== member.uid && reader.uid !== operator.uid)
  await request(owner, channels + '/' + channel + '/members/' + reader.uid, 204, 'PUT',
    { role: 'participant', history_visible: true })
  const { page, context } = await login(reader, reader.role)
  await page.goto(url)
  await page.getByTestId('message-list').getByText(secret, { exact: true }).waitFor()
  assert.deepEqual(await openLinks(page, message, path), { data: [], next_cursor: null })
  await page.getByText('Нет доступных задач', { exact: true }).waitFor()
  const html = await page.content()
  assert.ok(!html.includes(id) && !html.includes(title))
  await page.screenshot({ path: join(output, 'hidden-task.png'), animations: 'disabled' })
  evidence.hiddenTask = { message, visibleSource: true, status: 200, returned: 0 }
  await context.close()
}

async function candidate(owner, other) {
  const { page } = owner
  const created = await request(owner, channels, 201, 'POST', { type: 'team_private', title: 'S06 F2.3' })
  const channel = created.data.id
  const history = channels + '/' + channel + '/messages'
  const secret = 'Private text ' + randomUUID()
  const message = (await request(owner, history, 201, 'POST', { body: secret, client_message_id: randomUUID() })).data
  const path = history + '/' + message.id
  const url = '/messenger?' + new URLSearchParams({ workspace: account, company, chat: channel, kind: 'channel' })
  await page.goto(url)
  const row = await openActions(page, message.id)
  const opener = row.getByRole('button', { name: 'Создать задачу', exact: true })
  await opener.click()
  const title = page.getByRole('textbox', { name: 'Название', exact: true })
  await title.waitFor()
  assert.equal(await title.inputValue(), '')
  await page.keyboard.press('Escape')
  await title.waitFor({ state: 'hidden' })
  await page.waitForFunction((button) => document.activeElement === button, await opener.elementHandle())
  await opener.click()
  const taskTitle = 'S06 Task ' + randomUUID()
  await title.fill(taskTitle)
  await page.screenshot({ path: join(output, 'before.png'), animations: 'disabled' })

  const source = { kind: 'message', space: 'messenger', channelId: channel, messageId: message.id }
  await page.route('**' + createPath, async (route) => {
    const submitted = route.request()
    const input = submitted.postDataJSON()
    assert.deepEqual(input.source, source)
    assert.equal(input.title, taskTitle)
    assert.ok(!JSON.stringify(input).includes(secret))
    const key = submitted.headers()['idempotency-key']
    assert.ok(key)
    const result = await route.fetch({ maxRedirects: 0 })
    if (result.status() !== 201) {
      const problem = await result.json().catch(() => ({}))
      await writeFile(join(output, 'create-error.json'), JSON.stringify({ status: result.status(), code: problem.error_code }))
    }
    assert.equal(result.status(), 201)
    const task = await result.json()
    assert.ok(task.id)
    assert.equal(task.version, 1)
    evidence.attempts.push({ key, id: task.id, status: result.status() })
    if (evidence.attempts.length === 1) return route.abort('failed')
    return route.fulfill({ response: result })
  })
  const submit = page.getByRole('dialog').getByRole('button', { name: 'Создать задачу', exact: true })
  await Promise.all([
    page.waitForEvent('requestfailed', (req) => new URL(req.url()).pathname === createPath),
    submit.click(),
  ])
  await page.getByRole('dialog').getByRole('alert').waitFor()
  await submit.click()
  await title.waitFor({ state: 'hidden' })
  assert.equal(evidence.attempts.length, 2)
  assert.deepEqual(evidence.attempts[1], evidence.attempts[0])
  const id = evidence.attempts[0].id
  await page.unroute('**' + createPath)
  const read = taskRoot + '/' + id + '/source'
  assert.deepEqual(await request(owner, read, 200), { state: 'available', source })
  await page.goto(url)
  await taskLinks(page, message.id, path, id, taskTitle)
  await hiddenTask(owner, url, channel, message.id, path, id, taskTitle, secret)
  const membership = channels + '/' + channel + '/members/' + member.uid
  await request(owner, membership, 204, 'PUT', { role: 'participant', history_visible: false })
  await other.page.goto(url)
  await other.page.getByTestId('message-list').waitFor()
  assert.equal(await other.page.getByText(secret, { exact: true }).count(), 0)
  const hidden = await request(other, path + '/task-links', 404)
  assert.ok(!JSON.stringify(hidden).includes(id) && !JSON.stringify(hidden).includes(taskTitle))
  evidence.denied.push('history')

  const taskURL = '/work/tasks?' + new URLSearchParams({ workspace: account, company, task: id })
  await page.goto(taskURL)
  await page.getByText('Исходное сообщение', { exact: true }).waitFor()
  await page.reload()
  await page.getByText('Исходное сообщение', { exact: true }).waitFor()
  await page.getByRole('button', { name: 'Исходное сообщение', exact: true }).click()
  await sourcePosition(page, '/messenger', channel, message.id)
  await page.getByTestId('message-list').getByText(secret, { exact: true }).waitFor()
  await page.screenshot({ path: join(output, 'origin.png'), animations: 'disabled' })
  evidence.origin = { channel, message: message.id, task: id }
  await page.goto(taskURL)
  await page.getByText('Исходное сообщение', { exact: true }).waitFor()
  const current = (await request(owner, history, 200)).data.find((row) => row.id === message.id)
  assert.ok(Number.isInteger(current.revision))
  await request(owner, path, 204, 'DELETE', { revision: current.revision })
  assert.deepEqual(await request(owner, read, 200), { state: 'unavailable' })
  await page.reload()
  await page.getByText('Исходное сообщение недоступно', { exact: true }).waitFor()
  assert.equal(await page.getByText(secret, { exact: true }).count(), 0)
  await page.screenshot({ path: join(output, 'after.png'), animations: 'disabled' })

  const task = scenario.task
  const discussion = api + 'comms/discussions/task/' + task + '/messages'
  const sent = await request(other, discussion, 201, 'POST', { body: 'S06 discussion', client_message_id: randomUUID() })
  const createdTask = await request(other, createPath, 201, 'POST', {
    source: { kind: 'message', space: 'entity_discussions', channelId: sent.channel_id, messageId: sent.id },
    title: 'Discussion task', assigneeId: member.uid, requiresAcceptance: false,
  })
  await other.page.goto('/messenger/tasks?' + new URLSearchParams({ workspace: account, company, chat: task }))
  await taskLinks(other.page, sent.id, discussion + '/' + sent.id, createdTask.id, 'Discussion task')
  const assignments = api + 'access/assignments'
  const preview = await request(owner, assignments + '/preview', 200, 'POST',
    { userId: member.uid, roleId: role, scope: 'company', change: 'revoke' })
  await request(owner, assignments + '?assignment_id=' + preview.assignmentId, 204, 'DELETE', undefined, { 'If-Match': preview.ifMatch })
  await other.page.getByTestId('message-list').waitFor({ state: 'detached' })
  const denied = await request(other, discussion + '/' + sent.id + '/task-links', 403)
  assert.ok(!JSON.stringify(denied).includes(createdTask.id) && !JSON.stringify(denied).includes('Discussion task'))
  const revoked = await other.page.content()
  assert.ok(!revoked.includes(createdTask.id) && !revoked.includes('Discussion task'))
  evidence.denied.push('revoked')
}

try {
  const owner = await login(operator, operatorRole)
  if (stage === 'candidate') {
    await candidate(owner, await login(member, role))
  } else {
    const prior = JSON.parse(await readFile(process.env.CRM_F23_CANDIDATE, 'utf8'))
    const id = prior.attempts[0].id
    const old = await request(owner, taskRoot + '/' + id, 200)
    assert.equal(old.data.id, id)
    await owner.page.goto('/work/tasks?' + new URLSearchParams({ workspace: account, company, task: id }))
    await owner.page.getByText(old.data.title, { exact: true }).first().waitFor()
    await owner.page.screenshot({ path: join(output, 'rollback.png'), animations: 'disabled' })
    evidence.retained = id
  }
  await writeFile(join(output, stage + '.json'), JSON.stringify(evidence, null, 2) + '\n')
} finally {
  await browser.close()
}
