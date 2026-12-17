import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { mkdir, readFile } from 'node:fs/promises'
import path from 'node:path'
import { chromium } from 'playwright'

const {
  CRM_TEST_BASE_URL: origin, CRM_TEST_MODE: mode, CRM_FIXTURE_MANIFEST: manifest,
  FLEXCRM_TEST_RUN_ID: run, FLEXCRM_PROFILE: profile, CRM_EVIDENCE_DIR: evidence,
} = process.env
assert.ok(['local', 'product'].includes(mode) && profile === 'm1-mvp')
assert.match(origin, /^http:\/\/127\.0\.0\.1:[1-9]\d*$/)
assert.match(run, /^[a-f0-9]{8}$/)
assert.ok(evidence, 'A temporary evidence directory is required.')
const data = JSON.parse(await readFile(manifest, 'utf8'))
assert.ok(data.synthetic && data.environment === 'testing' && data.run_id === run)
assert.equal(data.origins[mode], origin)
const { north, south, west, actors, organization } = data
assert.ok(organization, 'The Organization owner fixtures are missing.')
const { source, names, southDepartment } = organization
for (const id of [source, southDepartment, data.reader, actors.boris.uid]) {
  assert.match(id, /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/)
}
assert.equal(north.account, south.account)
assert.notEqual(north.account, west.account)
const bootstrap = '/api/v1/ui/bootstrap'
const switchRole = '/api/v1/auth/switch-role'
const access = '/api/v1/access/'
const assignments = access + 'assignments'
const query = (id) => access + 'explain?' + new URLSearchParams({
  subject_id: actors.boris.uid, role_id: data.reader, capability: 'org.department.view',
  field: 'name', resource_type: 'org_department', resource_id: id,
})
const baseHeaders = { Origin: origin, Referer: origin + '/login', Accept: 'application/json' }
const browser = await chromium.launch()
const observations = []
const faults = []
await mkdir(evidence, { recursive: true })

async function open(actor, scope, interactive = false) {
  const context = await browser.newContext({ baseURL: origin, viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' })
  context.setDefaultTimeout(15000)
  await context.route('**/*', (route) =>
    new URL(route.request().url()).origin === origin ? route.continue() : route.abort())
  assert.equal((await context.request.get('/sanctum/csrf-cookie', { headers: baseHeaders, maxRedirects: 0 })).status(), 204)
  async function sessionPost(url, body, headers = baseHeaders) {
    const cookie = (await context.cookies(origin)).find((candidate) => candidate.name === 'XSRF-TOKEN')
    assert.ok(cookie)
    const response = await context.request.post(url, {
      headers: { ...headers, 'X-XSRF-TOKEN': decodeURIComponent(cookie.value), 'Idempotency-Key': randomUUID() },
      maxRedirects: 0, data: body,
    })
    assert.equal(response.status(), 200, url)
    return response.json()
  }
  await sessionPost('/api/v1/auth/login', { email: actor.email, password: actor.password, device_name: 'S06 F1.4' })
  const binding = await sessionPost('/api/v1/auth/switch-account', {
    account_id: scope.account, company_id: scope === south ? north.company : scope.company,
  })
  assert.equal(binding.account_id, scope.account)
  const headers = { ...baseHeaders, Authorization: 'Bearer ' + binding.assertion, 'FlexCrm-Company-Id': scope.company }
  async function activeRole() {
    const startup = await context.request.get(bootstrap, { headers, maxRedirects: 0 })
    assert.equal(startup.status(), 200)
    const { context: active } = await startup.json()
    assert.equal(active.company_id, scope.company)
    headers['FlexCrm-Active-Role'] = active.active_role_id
    return active
  }
  let active = await activeRole()
  if (active.active_role_id !== actor.role) {
    assert.ok(active.switchable_roles.some((role) => role.role_id === actor.role))
    await sessionPost(switchRole, { company_id: scope.company, role_id: actor.role }, headers)
    headers['FlexCrm-Active-Role'] = actor.role
    active = await activeRole()
  }
  assert.equal(active.active_role_id, actor.role)

  async function request(method, url, expected, body, more = {}) {
    const cookie = (await context.cookies(origin)).find((candidate) => candidate.name === 'XSRF-TOKEN')
    const response = await context.request.fetch(url, {
      method, data: body, maxRedirects: 0,
      headers: { ...headers, ...(method === 'GET' ? {} : {
        'X-XSRF-TOKEN': decodeURIComponent(cookie.value), 'Idempotency-Key': randomUUID(),
      }), ...more },
    })
    assert.ok(Array.isArray(expected) ? expected.includes(response.status()) : response.status() === expected,
      method + ' ' + url + ' returned ' + response.status())
    const payload = await response.json()
    observations.push({ method, pathname: new URL(response.url()).pathname, status: response.status(),
      ...(payload.operationId ? { operationId: payload.operationId } : {}) })
    return { response, payload }
  }

  let page
  if (interactive) {
    page = await context.newPage()
    page.on('pageerror', (error) => faults.push(error.name))
    const params = new URLSearchParams({ workspace: scope.account, company: scope.company })
    await page.goto('/admin/access?' + params)
    await page.getByRole('heading', { name: 'Доступ и роли' }).waitFor()
  }
  return { context, request, page }
}

async function selectOption(page, form, label, name) {
  const select = form.getByLabel(label, { exact: true })
  const input = select.locator('input:enabled')
  await input.waitFor({ state: 'attached' })
  await select.click()
  await input.fill(name)
  await page.getByRole('listbox').getByRole('option', { name, exact: true }).click()
  await select.getByText(name, { exact: true }).waitFor()
}

async function inspect(anna) {
  const { page } = anna
  const opener = page.getByRole('button', { name: 'Проверить доступ', exact: true })
  const form = page.getByRole('dialog', { name: 'Проверка доступа' })
  const click = (name) => form.getByRole('button', { name, exact: true }).click()
  const capture = (name) => page.screenshot({ path: path.join(evidence, name + '.png') })
  const choose = (label, name) => selectOption(page, form, label, name)
  async function decide(expected) {
    const [response] = await Promise.all([
      page.waitForResponse((response) => new URL(response.url()).pathname === access + 'explain'),
      click('Проверить право'),
    ])
    assert.equal(response.status(), 200)
    assert.match(response.headers()['cache-control'], /no-store/)
    const { allowed, trace } = await response.json()
    assert.equal(allowed, expected)
    assert.equal(trace.length, 6)
    observations.push({ decision: allowed, status: response.status() })
    await form.getByText(allowed ? 'Доступ разрешён' : 'Доступ закрыт', { exact: true }).waitFor()
  }
  async function mutate(grant) {
    const [forecast] = await Promise.all([
      page.waitForResponse((response) => new URL(response.url()).pathname === assignments + '/preview'),
      click(grant ? 'Проверить выдачу' : 'Проверить отзыв'),
    ])
    assert.equal(forecast.status(), 200)
    const preview = await forecast.json()
    assert.match(preview.ifMatch, /^"assignment-[0-9a-f]{64}"$/)
    const representationTag = forecast.headers().etag
    assert.ok(representationTag === preview.ifMatch || representationTag === `W/${preview.ifMatch}`)
    assert.match(forecast.headers()['cache-control'], /no-store/)
    await form.getByRole('heading', { name: grant ? 'Выдача роли' : 'Отзыв роли' }).waitFor()
    await capture(grant ? 'grant-preview' : 'revoke-preview')
    const method = grant ? 'POST' : 'DELETE'
    const [response] = await Promise.all([
      page.waitForResponse((response) => new URL(response.url()).pathname === assignments && response.request().method() === method),
      click(grant ? 'Назначить роль' : 'Отозвать роль'),
    ])
    assert.equal(response.status(), grant ? 201 : 204)
    const headers = response.request().headers()
    assert.equal(headers['if-match'], preview.ifMatch)
    assert.ok(headers['idempotency-key'])
    if (!grant) {
      assert.equal(new URL(response.url()).searchParams.get('assignment_id'), preview.assignmentId)
      assert.equal(response.request().postData(), null)
    }
    const receipt = grant ? await response.json() : null
    observations.push({ method, status: response.status(), operationId: response.headers()['flexcrm-operation-id'],
      assignment: receipt?.assignment_id ?? preview.assignmentId, epoch: receipt?.access_epoch })
    await form.getByText(grant ? 'Роль назначена.' : 'Роль отозвана.', { exact: true }).waitFor()
    await form.getByText(grant ? 'Доступ разрешён' : 'Доступ закрыт', { exact: true }).waitFor()
  }
  await opener.click()
  await form.waitFor()
  await page.keyboard.press('Escape')
  await form.waitFor({ state: 'hidden' })
  await page.waitForFunction(() => document.activeElement?.textContent?.trim() === 'Проверить доступ')
  await opener.click()
  await choose('Сотрудник', names.employee)
  await choose('Рабочая роль', 'S06 Наблюдатель')
  await choose('Объект', names.source)
  await decide(false)
  await capture('before')
  await mutate(true)
  await capture('granted')
  // Hold a real response from the old session while another tab switches roles.
  const held = Promise.withResolvers()
  const release = Promise.withResolvers()
  const timeout = setTimeout(() => held.reject(new Error('Delayed decision did not arrive')), 15000)
  const destination = page.url()
  await page.route('**/api/v1/access/explain?*', async (route) => {
    try {
      const response = await route.fetch()
      held.resolve(await response.json())
      await release.promise
      await route.fulfill({ response })
    } catch (error) {
      held.reject(error)
    }
  }, { times: 1 })
  const navigate = async (from, to) => {
    const { payload } = await anna.request('POST', switchRole, 200,
      { company_id: north.company, role_id: to }, { 'FlexCrm-Active-Role': from })
    assert.equal(payload.active_role_id, to)
    const [context] = await Promise.all([
      page.waitForResponse((response) => new URL(response.url()).pathname === bootstrap && response.status() === 200),
      page.goto(destination),
    ])
    assert.equal((await context.json()).context.active_role_id, to)
    assert.equal(await form.count(), 0)
  }
  try {
    await click('Проверить право')
    assert.equal((await held.promise).allowed, true)
    await navigate(actors.anna.role, actors.anna.second)
  } finally {
    clearTimeout(timeout)
    release.resolve()
  }
  assert.equal(await page.getByText('Доступ разрешён', { exact: true }).count(), 0)
  await navigate(actors.anna.second, actors.anna.role)
  await opener.click()
  await choose('Сотрудник', names.employee)
  await choose('Рабочая роль', 'S06 Наблюдатель')
  await choose('Объект', names.source)
  await decide(true)
  await mutate(false)
  await capture('after')
  await click('Закрыть')
  await form.waitFor({ state: 'hidden' })
  await opener.click()
  await form.getByLabel('Сотрудник', { exact: true }).waitFor()
  assert.equal(await form.getByText('Доступ разрешён').count(), 0)
  assert.equal(await form.getByText('Доступ закрыт').count(), 0)
  await page.keyboard.press('Escape')
}

async function checkSecondPage() {
  const { page, context, request } = await open(actors.vera, north, true)
  try {
    const { payload } = await request('GET', access + 'effective-permissions', 200)
    assert.ok(payload.permissions['access.assignments.manage'])
    assert.equal(payload.permissions['org.department.view'], undefined)
    const form = page.getByRole('dialog', { name: 'Проверка доступа' })
    const click = (name) => form.getByRole('button', { name, exact: true }).click()
    await page.getByRole('button', { name: 'Проверить доступ', exact: true }).click()
    const more = form.getByRole('button', { name: 'Показать ещё сотрудников', exact: true })
    const [pageTwo] = await Promise.all([
      page.waitForResponse((response) => {
        const url = new URL(response.url())
        return url.pathname === '/api/v1/org/users' && Boolean(url.searchParams.get('cursor'))
      }),
      more.click(),
    ])
    assert.equal(pageTwo.status(), 200)
    assert.ok((await pageTwo.json()).data.some((person) => person.full_name === 'S06-zz-101' && person.id))
    await more.waitFor({ state: 'hidden' })
    await selectOption(page, form, 'Сотрудник', 'S06-zz-101')
    await selectOption(page, form, 'Рабочая роль', 'S06 Читатель')
    await click('Проверить выдачу')
    await click('Назначить роль')
    await form.getByText('Роль назначена.', { exact: true }).waitFor()
    await page.screenshot({ path: path.join(evidence, 'page-two.png') })
    await click('Проверить отзыв')
    await click('Отозвать роль')
    await form.getByText('Роль отозвана.', { exact: true }).waitFor()
    observations.push({ secondPage: true, departments: false, rollback: true })
  } finally {
    await context.close()
  }
}

try {
  const anna = await open(actors.anna, north, true)
  const before = await anna.request('GET', query(source), 200)
  assert.equal(before.payload.allowed, false)
  await anna.request('GET', query(southDepartment), 404)
  await anna.request('GET', query(source), [403, 409], undefined, { 'FlexCrm-Active-Role': data.reader })
  const restricted = await open(actors.boris, north)
  await restricted.request('GET', query(source), 403)
  await restricted.request('POST', assignments + '/preview', 403, {
    userId: actors.boris.uid, roleId: data.reader, scope: 'company', change: 'grant',
  })
  await restricted.context.close()
  await checkSecondPage()
  await inspect(anna)
  const rollback = await anna.request('GET', query(source), 200)
  assert.equal(rollback.payload.allowed, false)
  assert.deepEqual(faults, [])
  process.stdout.write(JSON.stringify({ card: 'F1.4', run, mode, operations: observations, rollback: 'denied' }) + '\n')
} finally {
  await browser.close()
}
