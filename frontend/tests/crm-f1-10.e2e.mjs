import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { mkdir, readFile, writeFile } from 'node:fs/promises'
import path from 'node:path'
import { setTimeout as sleep } from 'node:timers/promises'
import { chromium } from 'playwright'

const {
  CRM_TEST_BASE_URL: origin, CRM_TEST_MODE: mode, CRM_FIXTURE_MANIFEST: manifest,
  FLEXCRM_TEST_RUN_ID: run, FLEXCRM_PROFILE: profile, CRM_EVIDENCE_DIR: evidence,
} = process.env
assert.ok(mode === 'local' && profile === 'm1-mvp' && evidence)
assert.match(run, /^[a-f0-9]{8}$/)
assert.match(origin, /^http:\/\/127\.0\.0\.1:[1-9]\d*$/)
const fixture = JSON.parse(await readFile(manifest, 'utf8'))
assert.ok(fixture.synthetic && fixture.environment === 'testing' && fixture.run_id === run)
assert.equal(fixture.origins.local, origin)
assert.equal(fixture.deliveryDirectory, '/dev/shm/f110-' + run + '-mail')
const { north, south, actors, organization } = fixture
assert.equal(north.account, south.account)
assert.notEqual(north.company, south.company)
assert.equal(north.database, south.database)
assert.match(north.database, new RegExp('^acc_[0-9a-f]{16}_sim_' + run + '_test$'))
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
for (const id of [north.company, north.departmentId, south.company, actors.vera.role]) assert.match(id, uuid)
const trace = []
const faults = []
const invitations = '/api/v1/org/invitations'
const members = (scope) => '/api/v1/org/companies/' + scope.company + '/members'
const bootstrap = '/api/v1/ui/bootstrap'
const browser = await chromium.launch()
await mkdir(evidence, { recursive: true })

async function open(actor, scope) {
  const context = await browser.newContext({ baseURL: origin, serviceWorkers: 'block', viewport: { width: 1440, height: 980 } })
  context.setDefaultTimeout(15000)
  await context.route('**/*', (route) => new URL(route.request().url()).origin === origin ? route.continue() : route.abort())
  const headers = { Origin: origin, Referer: origin + '/login', Accept: 'application/json' }
  async function send(method, url, expected, data, more = {}) {
    const token = (await context.cookies(origin)).find((cookie) => cookie.name === 'XSRF-TOKEN')
    const response = await context.request.fetch(url, {
      method, data, maxRedirects: 0,
      headers: { ...headers, ...(method === 'GET' ? {} : {
        'X-XSRF-TOKEN': decodeURIComponent(token.value), 'Idempotency-Key': randomUUID(),
      }), ...more },
    })
    const body = await response.json().catch(() => ({}))
    const status = response.status()
    trace.push({ method, path: url.split('?')[0].replace(/[a-f0-9-]{36}/g, '{id}'), status, error: body.error_code })
    assert.ok([expected].flat().includes(status), method + ' ' + url.split('?')[0] + ' returned ' + status + ' ' + (body.error_code ?? ''))
    return body
  }
  await send('GET', '/sanctum/csrf-cookie', 204)
  await send('POST', '/api/v1/auth/login', 200, { email: actor.email, password: actor.password, device_name: 'S06 F1.10' })
  if (scope) {
    const binding = await send('POST', '/api/v1/auth/switch-account', 200, { account_id: scope.account, company_id: north.company })
    assert.equal(binding.account_id, scope.account)
    headers.Authorization = 'Bearer ' + binding.assertion
    headers['FlexCrm-Company-Id'] = scope.company
    const active = await send('GET', bootstrap, 200)
    const role = (scope === north ? actor.roleA : actor.roleB) ?? actor.role
    assert.equal(active.context.active_role_id, role)
    assert.equal(active.context.company_id, scope.company)
    headers['FlexCrm-Active-Role'] = role
  }
  return { context, send }
}

async function accept(id, expected, key = randomUUID()) {
  assert.match(id, uuid)
  const message = JSON.parse(await readFile(path.join(fixture.deliveryDirectory, id + '.json'), 'utf8'))
  assert.ok(typeof message.invitation_token === 'string' && message.invitation_token.length <= 8192)
  const recipient = await open(actors.vera)
  return recipient.send('POST', '/api/v1/identity/invitations/accept', expected, message, { 'Idempotency-Key': key })
}

try {
  const owner = await open(actors.anna, north)
  const employee = await open(actors.boris, north)
  await employee.send('GET', invitations, 403)
  await employee.send('DELETE', members(north), 403, { user_id: actors.anna.uid })
  await owner.send('DELETE', members(south), 403, { user_id: actors.boris.uid })

  const page = await owner.context.newPage()
  page.on('pageerror', (err) => faults.push(err.name))
  const button = (name) => page.getByRole('button', { name, exact: true })
  const visit = '/admin/organization?workspace=' + north.account + '&company=' + north.company
  assert.equal((await page.goto(visit)).status(), 200)
  await page.getByRole('heading', { name: 'Структура компании' }).waitFor()
  async function closeTo(initiator) {
    await page.keyboard.press('Escape')
    await page.getByRole('dialog').waitFor({ state: 'hidden' })
    await page.waitForFunction((node) => node === document.activeElement, await initiator.elementHandle())
  }
  const launcher = button('Приглашения')
  await launcher.click()
  const address = page.getByPlaceholder('name@example.org')
  await address.waitFor()
  await closeTo(launcher)
  await launcher.click()
  await address.fill(actors.vera.email)
  const roleOptions = await owner.send('GET', invitations + '/role-options', 200)
  const employeeRole = roleOptions.data.find((option) => option.id === actors.vera.role)
  assert.ok(employeeRole, 'The fixture role must be assignable by the company owner')
  await page.getByLabel('Назначаемая роль', { exact: true }).click()
  await page.getByRole('listbox').getByRole('option', { name: employeeRole.label, exact: true }).click()
  // The server commits the actual request. Drop its response before it reaches the open form.
  let lost
  const intercept = async (route) => {
    if (route.request().method() !== 'POST') return route.fallback()
    const result = await route.fetch()
    const data = await result.json()
    lost = { key: route.request().headers()['idempotency-key'], id: data.id, operationId: data.operationId, status: result.status() }
    await route.abort('failed')
  }
  await page.route('**' + invitations, intercept)
  await button('Отправить приглашение').click()
  await button('Проверить результат').waitFor()
  await page.unroute('**' + invitations, intercept)
  assert.equal(lost.status, 201)
  await closeTo(launcher)
  await launcher.click()
  const [created] = await Promise.all([
    page.waitForResponse((response) => new URL(response.url()).pathname === invitations && response.request().method() === 'POST'),
    button('Проверить результат').click(),
  ])
  assert.equal(created.status(), 201)
  assert.ok(lost.key && lost.key === created.request().headers()['idempotency-key'])
  const first = await created.json()
  assert.equal(first.id, lost.id)
  assert.equal(first.operationId, lost.operationId)
  assert.equal(first.status, 'pending')
  assert.equal(first.delivery_status, 'failed')
  assert.ok(!('invitation_token' in first) && !('token_hash' in first))
  await page.getByText('Письмо не доставлено', { exact: true }).waitFor()
  await button('Отправить повторно').click()
  await page.getByText('Письмо отправлено', { exact: true }).waitFor()
  async function resend(invitation) {
    assert.equal(invitation.delivery_status, 'failed')
    const pending = await owner.send('GET', invitations + '?status=pending', 200)
    const current = pending.data.find((item) => item.id === invitation.id)
    assert.ok(current?.etag)
    const headers = { 'Idempotency-Key': randomUUID(), 'If-Match': current.etag }
    const url = invitations + '/' + current.id + '/resend'
    const result = await owner.send('POST', url, 200, {}, headers)
    assert.equal(result.id, current.id)
    assert.equal(result.delivery_status, 'sent')
    assert.equal(result.status, 'pending')
    assert.deepEqual(result, await owner.send('POST', url, 200, {}, headers))
  }
  const payload = { target_role_id: actors.vera.role, delivery_email: actors.vera.email, department_id: north.departmentId }
  await owner.send('POST', invitations, 409, payload)
  await button('Исправить адрес').click()
  await page.getByText(/Старая ссылка отозвана/).waitFor()
  await closeTo(launcher)
  await accept(first.id, [403, 404, 409, 410, 422, 503])
  const revoked = await owner.send('GET', invitations + '?status=revoked', 200)
  assert.ok(revoked.data.some((row) => row.id === first.id))
  const short = await owner.send('POST', invitations, 201, { ...payload, expires_in_seconds: 6 })
  await resend(short)
  await sleep(6800)
  await accept(short.id, [410, 422])
  const expired = await owner.send('GET', invitations + '?status=expired', 200)
  assert.ok(expired.data.some((row) => row.id === short.id))
  const before = await owner.send('GET', '/api/v1/org/users?q=', 200)
  assert.ok(!before.data.some((row) => row.id === actors.vera.uid))

  const key = { 'Idempotency-Key': randomUUID() }
  const issued = await owner.send('POST', invitations, 201, payload, key)
  const replay = await owner.send('POST', invitations, 201, payload, key)
  assert.equal(issued.id, replay.id)
  assert.ok(issued.operationId && issued.operationId === replay.operationId)
  await resend(issued)
  const acceptance = randomUUID()
  const result = await accept(issued.id, 200, acceptance)
  assert.equal(result.org_user_id, actors.vera.uid)
  assert.deepEqual(result, await accept(issued.id, 200, acceptance))
  const accepted = await owner.send('GET', invitations + '?status=accepted&department_id=' + north.departmentId, 200)
  assert.equal(accepted.data.filter((row) => row.id === issued.id && row.accepted_by_identity_id === actors.vera.uid).length, 1)
  await open(actors.vera, north)
  await button(organization.names.source).click()
  const card = button('Карточка ' + organization.names.employee)
  await card.click()
  await button('Исключить из компании').waitFor()
  await closeTo(card)
  await card.click()
  await button('Исключить из компании').click()
  const replies = []
  page.on('response', (response) => {
    if (new URL(response.url()).pathname === members(north) && response.request().method() === 'DELETE') {
      replies.push({ status: response.status(), key: response.request().headers()['idempotency-key'] })
    }
  })
  const restricted = await employee.context.newPage()
  restricted.on('pageerror', (err) => faults.push(err.name))
  assert.equal((await restricted.goto(visit)).status(), 200)
  await restricted.getByRole('button', { name: organization.names.source, exact: true }).click()
  const restrictedCard = restricted.getByRole('button', { name: 'Карточка ' + organization.names.employee, exact: true })
  await restrictedCard.click()
  const panel = restricted.getByRole('dialog')
  await panel.getByText('Отдел · ' + organization.names.source, { exact: true }).waitFor()
  assert.ok((await panel.innerText()).includes(organization.names.employee))
  assert.equal(await restricted.getByRole('button', { name: /Исключить из компании|Приглашения/ }).count(), 0)
  await button('Подтвердить исключение').click()
  const completed = page.getByText('Сотрудник исключён из компании.', { exact: true })
  for (let attempt = 0; attempt < 20 && !await completed.isVisible(); attempt++) {
    await sleep(1100)
    const retry = button('Проверить результат')
    if (await retry.isVisible() && await retry.isEnabled()) await retry.click()
  }
  await completed.waitFor()
  assert.equal(replies.at(-1)?.status, 204)
  assert.ok(replies[0].key && replies.every((reply) => reply.key === replies[0].key))
  assert.ok(replies.slice(0, -1).every((reply) => reply.status === 503))
  await panel.waitFor({ state: 'hidden' })
  await restrictedCard.waitFor({ state: 'detached' })
  assert.equal(await restricted.getByText('Отдел · ' + organization.names.source, { exact: true }).count(), 0)
  await employee.send('GET', bootstrap, [401, 403, 404])
  const other = await employee.send('GET', bootstrap, 200, undefined, { 'FlexCrm-Company-Id': south.company, 'FlexCrm-Active-Role': actors.boris.roleB ?? actors.boris.role })
  assert.equal(other.context.company_id, south.company)
  assert.equal(other.context.active_role_id, actors.boris.roleB ?? actors.boris.role)
  const after = await owner.send('GET', '/api/v1/org/users?q=', 200)
  assert.ok(!after.data.some((row) => row.id === actors.boris.uid))
  assert.ok(after.data.some((row) => row.id === actors.vera.uid))
  assert.deepEqual(faults, [])
  trace.push({ directEntry: true, focusRestored: true, lostReplyRecovered: true, deliveryRetry: true, restrictedPanelCleared: true, sameCommand: true, preservedSecondCompany: true })
  console.log(JSON.stringify({ run, companyRemoval: replies.map(({ status }) => status), observations: trace.length }))
} finally {
  await browser.close()
  await writeFile(path.join(evidence, 'member-lifecycle.json'), JSON.stringify({ run, trace, faults }, null, 2), { mode: 0o600 })
}
