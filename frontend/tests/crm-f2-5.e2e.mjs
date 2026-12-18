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
const evidence = { run, channel: null, operation: null, replay: [], conflict: null, denied: null }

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
  assert.equal((await post('login', { email: actor.email, password: actor.password, device_name: 'S06 F2.5' })).identity_id, actor.uid)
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

async function request(actor, path, status, method = 'GET', data) {
  const cookie = (await actor.context.cookies(origin)).find((item) => item.name === 'XSRF-TOKEN')
  const response = await actor.context.request.fetch(path, {
    method, data, maxRedirects: 0,
    headers: { ...actor.headers, Origin: origin, ...(method === 'GET' ? {} : {
      'X-XSRF-TOKEN': decodeURIComponent(cookie.value), 'Idempotency-Key': randomUUID(),
    }) },
  })
  assert.equal(response.status(), status, method + ' ' + path.split('?')[0])
  return status === 204 ? null : response.json()
}

try {
  const owner = await login(operator, operatorRole)
  const other = await login(member, role)
  const create = owner.page.getByRole('button', { name: 'Создать чат', exact: true })
  await create.click()
  const creation = owner.page.getByRole('dialog', { name: 'Создать чат' })
  await creation.waitFor()
  await owner.page.keyboard.press('Escape')
  await creation.waitFor({ state: 'hidden' })
  await owner.page.waitForFunction((button) => document.activeElement === button, await create.elementHandle())
  await create.click()
  await creation.getByLabel('Тип чата').selectOption('team_private')
  await creation.getByLabel('Название').fill('S06 F2.5')
  const [created] = await Promise.all([
    owner.page.waitForResponse((response) => new URL(response.url()).pathname === channels && response.request().method() === 'POST'),
    creation.getByRole('button', { name: 'Создать чат', exact: true }).click(),
  ])
  assert.equal(created.status(), 201)
  const { data: channel } = await created.json()
  await owner.page.waitForURL((value) => value.searchParams.get('kind') === 'channel' && value.searchParams.get('chat') === channel.id)
  evidence.channel = channel.id
  const base = channels + '/' + channel.id
  const history = base + '/messages'
  const oldText = 'S06 previous history ' + randomUUID()
  await request(owner, history, 201, 'POST', { body: oldText, client_message_id: randomUUID() })
  await request(owner, base + '/members/' + member.uid, 204, 'PUT', { role: 'participant', history_visible: false })
  const body = 'S06 new message ' + randomUUID()
  const { data: message } = await request(owner, history, 201, 'POST', { body, client_message_id: randomUUID() })
  const path = history + '/' + message.id
  const url = '/messenger?' + new URLSearchParams({ workspace: account, company, kind: 'channel', chat: channel.id })
  await owner.page.goto(url)
  await other.page.goto(url)
  await owner.page.getByText(body, { exact: true }).waitFor()
  await other.page.getByText(body, { exact: true }).waitFor()
  assert.equal(await other.page.getByText(oldText, { exact: true }).count(), 0)
  await owner.page.screenshot({ path: join(output, 'f25-before.png'), animations: 'disabled' })
  const details = owner.page.getByRole('button', { name: 'Сведения о чате' })
  await details.click()
  const roster = owner.page.getByRole('region', { name: 'Участники' })
  await roster.getByRole('heading', { name: 'Участники' }).waitFor()
  await roster.getByRole('listitem').nth(1).waitFor()
  await owner.page.keyboard.press('Escape')
  await roster.waitFor({ state: 'hidden' })
  await owner.page.waitForFunction((button) => document.activeElement === button, await details.elementHandle())
  assert.equal(await details.evaluate((button) => document.activeElement === button), true)
  const command = { emoji: '👍', present: true, operation_id: randomUUID() }
  evidence.operation = command.operation_id
  await request(other, path + '/reactions', 200, 'PUT', command)
  await request(other, path + '/reactions', 200, 'PUT', command)
  for (const actor of [owner, other]) {
    const page = await request(actor, history, 200)
    assert.equal(page.data.find((row) => row.id === message.id).reaction_summary['👍'], 1)
    evidence.replay.push(1)
  }
  const current = (await request(owner, history, 200)).data.find((row) => row.id === message.id)
  const replacement = 'S06 edited ' + randomUUID()
  const edited = await request(owner, path, 200, 'PATCH', { revision: current.revision, body: replacement })
  assert.equal(edited.data.body, replacement)
  await request(owner, path, 409, 'PATCH', { revision: current.revision, body: 'Stale S06 edit' })
  evidence.conflict = 409
  await owner.page.reload()
  await owner.page.getByText(replacement, { exact: true }).waitFor()
  await owner.page.getByRole('button', { name: 'Поиск в чате' }).click()
  await owner.page.getByRole('textbox', { name: 'Поиск сообщений' }).fill(replacement)
  await owner.page.getByRole('button', { name: 'Найти', exact: true }).click()
  await owner.page.getByRole('button', { name: replacement, exact: true }).click()
  await owner.page.waitForURL((value) => value.searchParams.get('message') === message.id)
  await owner.page.screenshot({ path: join(output, 'f25-after.png'), animations: 'disabled' })
  await request(owner, path, 204, 'DELETE', { revision: edited.data.revision })
  await request(owner, base + '/members/' + member.uid, 204, 'PUT', { role: null, history_visible: false })
  await request(other, history, 403, 'POST', { body: 'Excluded draft', client_message_id: randomUUID() })
  evidence.denied = 403
  await writeFile(join(output, 'f25-browser.json'), JSON.stringify(evidence, null, 2))
} finally {
  await browser.close()
}
