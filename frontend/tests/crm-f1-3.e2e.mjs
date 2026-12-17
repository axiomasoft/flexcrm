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
const { source, target, child, names, southDepartment, westDepartment, inheritedProject } = organization
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
for (const id of [source, target, child, southDepartment, westDepartment, inheritedProject]) assert.match(id, uuid)
for (const name of Object.values(names)) assert.match(name, /^S06-/)
assert.equal(north.account, south.account)
assert.notEqual(north.account, west.account)

const org = '/api/v1/org'
const bootstrap = '/api/v1/ui/bootstrap'
const departments = org + '/departments'
const switchRole = '/api/v1/auth/switch-role'
const transfers = (id) => org + '/departments/' + id + '/transfer-member'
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
  await sessionPost('/api/v1/auth/login', { email: actor.email, password: actor.password, device_name: 'S06 F1.3' })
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
    const [result] = await Promise.all([
      orgResponse(page, 'GET', org + '/departments'),
      page.goto('/admin/organization?' + params),
    ])
    await page.getByRole('heading', { name: 'Структура компании' }).waitFor()
    if (!result.ok()) {
      const problem = await result.json()
      await page.screenshot({ path: path.join(evidence, 'root-denied.png') })
      assert.fail('Department roots returned ' + result.status() + ' (' + problem.error_code + ')')
    }
  }
  return { context, request, page, active }
}

function orgResponse(page, method, pathname, query = () => true) {
  return page.waitForResponse((response) => {
    const url = new URL(response.url())
    return url.pathname === pathname && response.request().method() === method && query(url.searchParams, response)
  })
}

function isDepartmentCreate(request) {
  return request.method() === 'POST' && new URL(request.url()).pathname === departments
}

function clientCommand(request) {
  const headers = request.headers()
  return {
    body: request.postData(),
    key: headers['idempotency-key'],
    company: headers['flexcrm-company-id'],
    role: headers['flexcrm-active-role'],
  }
}

async function submitDepartment(page, form, delivery = 'received') {
  const endpoint = (url) => url.origin === origin && url.pathname === departments
  const conflict = delivery === 'unknown' ? 'org.test_unknown_conflict' : 'org.command_in_progress'
  const captured = Promise.withResolvers()
  const intercept = async (route) => {
    if (!isDepartmentCreate(route.request())) return route.fallback()
    try {
      const request = clientCommand(route.request())
      assert.match(request.key ?? '', /^[!-~]{1,96}$/)
      assert.equal(request.company, north.company)
      assert.equal(request.role, actors.anna.role)
      let payload
      let replayed
      if (delivery !== 'uncommitted') {
        const upstream = await route.fetch({ timeout: 10000, maxRedirects: 0 })
        assert.equal(upstream.status(), 201, 'Actual create must return a receipt')
        payload = await upstream.json()
        assert.match(payload.id, uuid)
        replayed = upstream.headers()['flexcrm-idempotency-replayed'] === 'true'
        if (delivery === 'received') await route.fulfill({ response: upstream })
      }
      if (delivery === 'timedout') {
        await route.abort('timedout')
      } else if (delivery === 'malformed') {
        await route.fulfill({ status: 201, contentType: 'application/json', body: '{' })
      } else if (delivery !== 'received') {
        await route.fulfill({ status: 409, contentType: 'application/problem+json', json: { error_code: conflict } })
      }
      captured.resolve({ request, payload, replayed })
    } catch (error) {
      await route.abort().catch(() => undefined)
      captured.reject(error instanceof assert.AssertionError ? error : new Error('Department create response fixture failed'))
    }
  }
  await page.route(endpoint, intercept)
  try {
    const delivered = delivery === 'timedout'
      ? page.waitForEvent('requestfailed', isDepartmentCreate)
      : orgResponse(page, 'POST', departments)
    const [exchange, response] = await Promise.all([
      captured.promise, delivered, form.getByRole('button', { name: 'Создать отдел', exact: true }).click(),
    ])
    const observed = delivery === 'timedout'
      ? { networkError: response.failure()?.errorText }
      : { status: response.status() }
    if (delivery === 'timedout') assert.equal(observed.networkError, 'net::ERR_TIMED_OUT')
    else assert.equal(observed.status, delivery === 'received' || delivery === 'malformed' ? 201 : 409)
    if (observed.status === 409) {
      assert.equal((await response.json()).error_code, conflict)
      observed.errorCode = conflict
    } else if (delivery === 'malformed') {
      assert.equal(await response.text(), '{')
    }
    if (delivery !== 'received') {
      await form.getByText('Не удалось подтвердить результат. Повторите ту же команду.', { exact: true }).waitFor()
    }
    observations.push({ method: 'POST', pathname: departments, ...observed, delivery, replayed: exchange.replayed,
      departmentId: exchange.payload?.id })
    return exchange
  } finally {
    await page.unroute(endpoint, intercept)
  }
}

async function newDepartment(page) {
  await page.getByRole('button', { name: 'Новый отдел', exact: true }).click()
  const form = page.getByRole('dialog', { name: 'Новый отдел' })
  await form.waitFor()
  return form
}

async function chooseHead(page, form, person) {
  await form.getByLabel('Руководитель', { exact: true }).click()
  await page.getByRole('option', { name: person, exact: true }).click()
}

async function verifyLeadership(anna, department, deputy) {
  const { page } = anna
  const leadershipPath = departments + '/' + department.id + '/leadership'
  const [unfiltered, leadership] = await Promise.all([
    orgResponse(page, 'GET', org + '/users', (params) => params.get('departmentId') === department.id),
    orgResponse(page, 'GET', leadershipPath),
  ])
  assert.equal(leadership.status(), 200)
  const data = await leadership.json()
  assert.deepEqual(data.head, { id: actors.boris.uid, full_name: names.employee })
  assert.deepEqual(data.deputies.data, [{ id: deputy.id, full_name: deputy.full_name }])
  assert.equal(unfiltered.status(), 200)
  const people = (await unfiltered.json()).data
  assert.equal(people.some((person) => person.id === actors.boris.uid), false)
  assert.equal(people.some((person) => person.id === deputy.id), true)
  const headLabel = page.locator('dl div').filter({ has: page.getByText('Руководитель', { exact: true }) }).locator('dd')
  const deputyLabel = page.locator('dl div').filter({ has: page.getByText('Заместители', { exact: true }) }).locator('dd')
  await headLabel.filter({ hasText: names.employee }).waitFor()
  await deputyLabel.filter({ hasText: deputy.full_name }).waitFor()
  const excluded = 'S06-' + randomUUID()
  const [filtered] = await Promise.all([
    orgResponse(page, 'GET', org + '/users', (params) => params.get('departmentId') === department.id && params.get('q') === excluded),
    page.getByPlaceholder('Поиск в отделе', { exact: true }).fill(excluded),
  ])
  assert.equal(filtered.status(), 200)
  assert.deepEqual((await filtered.json()).data, [])
  await page.getByText('Сотрудники не найдены.', { exact: true }).waitFor()
  assert.equal(await headLabel.textContent(), names.employee)
  assert.equal(await deputyLabel.textContent(), deputy.full_name)
  observations.push({ method: 'GET', pathname: leadershipPath, status: 200, head: data.head.id,
    deputies: data.deputies.data.map((person) => person.id), filteredMembers: 0 })
}

async function verifyCreateRetries(anna) {
  const { page } = anna
  const stamp = 'S06-' + run + '-' + randomUUID().slice(0, 8)
  let submissions = 0
  const countSubmission = (request) => { if (isDepartmentCreate(request)) submissions++ }
  page.on('request', countSubmission)
  try {
    const form = await newDepartment(page)
    const retryName = stamp + '-повтор'
    await form.getByLabel('Название отдела', { exact: true }).fill(retryName)
    await form.getByLabel('Целевой отдел', { exact: true }).click()
    await page.getByRole('option', { name: names.source, exact: true }).click()
    await chooseHead(page, form, names.employee)
    assert.equal(submissions, 0)

    const initial = await submitDepartment(page, form, 'in_progress')
    assert.equal(initial.replayed, false)
    assert.deepEqual(JSON.parse(initial.request.body), { name: retryName, parent_id: source, head_user_id: actors.boris.uid })
    let expectedSubmissions = 1
    for (const delivery of ['unknown', 'timedout', 'malformed', 'received']) {
      assert.equal(submissions, expectedSubmissions, 'The next attempt requires an explicit click')
      const replay = await submitDepartment(page, form, delivery)
      expectedSubmissions++
      assert.equal(replay.replayed, true)
      assert.deepEqual(replay.request, initial.request)
      assert.deepEqual(replay.payload, initial.payload)
    }
    await form.waitFor({ state: 'hidden' })
    await page.locator('dl dd').filter({ hasText: names.employee }).waitFor()
    const matches = await anna.request('GET', departments + '?q=' + encodeURIComponent(retryName), 200)
    assert.deepEqual(matches.payload.data.filter((department) => department.name === retryName)
      .map((department) => department.id), [initial.payload.id])

    const directory = await anna.request('GET', org + '/users?limit=100', 200)
    const deputy = directory.payload.data.find((person) => person.id === actors.anna.uid)
    assert.ok(deputy?.full_name)
    await anna.request('POST', departments + '/' + initial.payload.id + '/members', 201, {
      user_id: deputy.id, member_role: 'deputy', is_primary: false, add_only: true,
    })
    await page.getByRole('button', { name: 'Раскрыть: ' + names.source, exact: true }).click()
    await Promise.all([
      verifyLeadership(anna, initial.payload, deputy),
      page.getByRole('button', { name: retryName, exact: true }).click(),
    ])

    const changed = await newDepartment(page)
    const title = changed.getByLabel('Название отдела', { exact: true })
    await title.fill(stamp + '-черновик')
    await chooseHead(page, changed, names.employee)
    const draft = await submitDepartment(page, changed, 'uncommitted')
    expectedSubmissions++
    const confirmedName = stamp + '-подтверждён'
    await title.fill(confirmedName)
    assert.equal(submissions, expectedSubmissions)
    const renamed = await submitDepartment(page, changed, 'uncommitted')
    expectedSubmissions++
    assert.notEqual(renamed.request.key, draft.request.key)
    assert.deepEqual(JSON.parse(renamed.request.body), { ...JSON.parse(draft.request.body), name: confirmedName })
    await chooseHead(page, changed, deputy.full_name)
    assert.equal(submissions, expectedSubmissions)
    const approved = await submitDepartment(page, changed)
    expectedSubmissions++
    assert.equal(approved.replayed, false)
    assert.notEqual(approved.request.key, renamed.request.key)
    assert.deepEqual(JSON.parse(approved.request.body), { ...JSON.parse(renamed.request.body), head_user_id: deputy.id })
    await changed.waitFor({ state: 'hidden' })
    const ignored = await anna.request('GET', departments + '?q=' + encodeURIComponent(stamp + '-черновик'), 200)
    assert.deepEqual(ignored.payload.data, [])

    const outstanding = await newDepartment(page)
    await outstanding.getByLabel('Название отдела', { exact: true }).fill(stamp + '-смена-роли')
    const pending = await submitDepartment(page, outstanding, 'uncommitted')
    expectedSubmissions++
    assert.equal(submissions, expectedSubmissions)
    const otherRole = anna.active.switchable_roles.find((role) => role.role_id === actors.anna.second)
    assert.ok(otherRole && otherRole.role_id !== initial.request.role)
    const second = await anna.context.newPage()
    try {
      await second.goto(page.url())
      await second.getByRole('button', { name: 'Меню профиля' }).click()
      const [switched, boot] = await Promise.all([
        orgResponse(second, 'POST', switchRole),
        orgResponse(second, 'GET', bootstrap, (_params, response) =>
          response.request().headers()['flexcrm-active-role'] === otherRole.role_id),
        second.getByRole('button', { name: otherRole.name, exact: true }).click(),
      ])
      assert.equal(switched.status(), 200)
      assert.equal(boot.status(), 200)
      const active = (await boot.json()).context
      assert.equal(active.active_role_id, otherRole.role_id)
      assert.equal(active.company_id, initial.request.company)
      observations.push({ method: 'POST', pathname: switchRole, status: switched.status(), roleId: active.active_role_id })

      const binding = await boot.request().headerValue('authorization')
      assert.ok(binding, 'The new role bootstrap sends an assertion')
      for (const exchange of [initial, pending]) {
        const denied = await anna.request('POST', departments, [403, 409], exchange.request.body, {
          Authorization: binding, 'Content-Type': 'application/json',
          'FlexCrm-Active-Role': otherRole.role_id, 'Idempotency-Key': exchange.request.key,
        })
        assert.equal(denied.response.headers()['flexcrm-idempotency-replayed'], undefined)
        assert.equal(denied.payload.id, undefined)
        if (denied.response.status() === 409) assert.equal(denied.payload.error_code, 'org.idempotency_key_conflict')
      }

      const [refreshed] = await Promise.all([
        orgResponse(page, 'GET', bootstrap),
        page.reload(),
      ])
      assert.equal(refreshed.status(), 200)
      assert.equal((await refreshed.json()).context.active_role_id, otherRole.role_id)
      await outstanding.waitFor({ state: 'hidden' })
      assert.equal(submissions, expectedSubmissions, 'The browser must not replay the retired department command')
    } finally {
      await second.close()
    }
  } finally {
    page.off('request', countSubmission)
  }
}

try {
  const anna = await open(actors.anna, north, true)
  const boris = await open(actors.boris, north)
  const otherCompany = await open(actors.anna, south)
  const neighbor = await open(actors.west, west)
  const { page } = anna

  await page.getByRole('button', { name: names.source, exact: true }).waitFor()
  assert.equal(await page.getByRole('button', { name: names.child, exact: true }).count(), 0)
  const childResponse = page.waitForResponse((response) => {
    const url = new URL(response.url())
    return url.pathname === org + '/departments' && url.searchParams.get('parentId') === source
  })
  await page.getByRole('button', { name: 'Раскрыть: ' + names.source }).click()
  assert.equal((await childResponse).status(), 200)
  await page.getByRole('button', { name: names.child, exact: true }).waitFor()

  const pendingDetail = orgResponse(page, 'GET', org + '/departments/' + source)
  await page.getByRole('button', { name: names.source, exact: true }).click()
  const detail = await pendingDetail
  assert.equal(detail.status(), 200)
  assert.match(detail.headers()['flexcrm-write-etag'] ?? '', /^"v[0-9]+-[a-f0-9]{8}"$/)
  const transfer = page.getByRole('button', { name: 'Перевести ' + names.employee, exact: true })
  try {
    await transfer.waitFor()
  } catch (error) {
    await page.screenshot({ path: path.join(evidence, 'inspector-failed.png') })
    const messages = await page.getByRole('alert').allTextContents()
    throw new Error('Inspector unavailable: ' + messages.join(' | '), { cause: error })
  }
  await page.screenshot({ path: path.join(evidence, 'before.png') })
  await page.setViewportSize({ width: 390, height: 844 })
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1))
  await page.screenshot({ path: path.join(evidence, 'mobile.png') })
  await page.setViewportSize({ width: 1440, height: 900 })
  await transfer.click()
  const dialog = page.getByRole('dialog', { name: 'Перевести сотрудника' })
  await dialog.waitFor()
  await page.keyboard.press('Escape')
  await dialog.waitFor({ state: 'hidden' })
  assert.ok(await transfer.evaluate((button) => button === document.activeElement))
  await transfer.click()
  await dialog.getByLabel('Целевой отдел', { exact: true }).click()
  await page.getByRole('option', { name: names.target, exact: true }).click()
  const pendingPreview = orgResponse(page, 'POST', org + '/departments/change-preview')
  await dialog.getByRole('button', { name: 'Предпросмотр последствий' }).click()
  const previewResponse = await pendingPreview
  assert.equal(previewResponse.status(), 200)
  const preview = await previewResponse.json()
  assert.equal(preview.impact.memberCount, 1)
  assert.deepEqual(preview.impact.affectedProjectIds, [inheritedProject])
  assert.deepEqual(preview.impact.lostPermissions, ['projects.project.view'])
  await dialog.getByRole('heading', { name: 'Последствия изменения' }).waitFor()
  await page.screenshot({ path: path.join(evidence, 'preview.png') })
  const pendingTransfer = orgResponse(page, 'POST', transfers(source))
  await dialog.getByRole('button', { name: 'Подтвердить изменение' }).click()
  const response = await pendingTransfer
  assert.equal(response.status(), 200)
  const result = await response.json()
  assert.match(result.operationId, uuid)
  assert.equal(result.departmentId, target)
  assert.equal(response.headers()['flexcrm-write-etag'], undefined)
  assert.ok(result.orgEpoch > preview.expectedOrgEpoch)
  const outbound = response.request()
  assert.equal(outbound.headers()['flexcrm-company-id'], north.company)
  assert.equal(outbound.headers()['flexcrm-active-role'], actors.anna.role)
  assert.match(outbound.headers()['idempotency-key'], /^[!-~]{1,96}$/)
  assert.deepEqual(outbound.postDataJSON(), {
    userId: actors.boris.uid, targetDepartmentId: target, memberRole: 'member',
    isPrimary: true, previewRef: preview.previewRef, expectedOrgEpoch: preview.expectedOrgEpoch,
  })
  await page.getByText('Перевод выполнен.', { exact: true }).waitFor()
  await page.screenshot({ path: path.join(evidence, 'after.png') })

  const after = await Promise.all([source, target].map((department) =>
    anna.request('GET', org + '/users?departmentId=' + department, 200)))
  assert.equal(after[0].payload.data.some((person) => person.id === actors.boris.uid), false)
  assert.equal(after[1].payload.data.some((person) => person.id === actors.boris.uid && person.is_primary), true)
  const replay = await anna.request('POST', transfers(source), 200, outbound.postDataJSON(),
    { 'Idempotency-Key': outbound.headers()['idempotency-key'] })
  assert.equal(replay.response.headers()['flexcrm-idempotency-replayed'], 'true')
  assert.deepEqual(replay.payload, result)
  assert.equal(replay.response.headers()['flexcrm-write-etag'], undefined)

  for (const [session, outOfScope] of [[anna, southDepartment], [anna, westDepartment], [otherCompany, source], [neighbor, source]]) {
    const rejected = await session.request('GET', org + '/departments/' + outOfScope, [403, 404])
    assert.ok(!JSON.stringify(rejected.payload).includes(names.source))
  }
  await boris.request('POST', org + '/departments/change-preview', 403, {
    departmentId: source, change: 'close', expectedVersion: 1,
  })

  await page.getByRole('button', { name: 'Подобрать команду' }).click()
  const team = page.getByRole('dialog', { name: 'Подбор команды проекта' })
  await team.getByRole('checkbox', { name: 'Выбрать отдел ' + names.target }).check()
  assert.equal(await team.getByRole('button', { name: 'Сохранить команду' }).isDisabled(), true)
  await team.getByRole('button', { name: 'Подтвердить выбор' }).click()
  await team.waitFor({ state: 'hidden' })
  await page.getByText('Выбрано отделов: 1. Выбрано сотрудников: 0.').waitFor()

  const targetDetail = await anna.request('GET', org + '/departments/' + target, 200)
  const reverse = await anna.request('POST', org + '/departments/change-preview', 200, {
    departmentId: target, change: 'reassign', userId: actors.boris.uid, targetDepartmentId: source,
    expectedVersion: targetDetail.payload.version, memberRole: 'member', isPrimary: true,
  })
  const reverted = await anna.request('POST', transfers(target), 200, {
    userId: actors.boris.uid, targetDepartmentId: source, memberRole: 'member', isPrimary: true,
    previewRef: reverse.payload.previewRef, expectedOrgEpoch: reverse.payload.expectedOrgEpoch,
  })
  assert.equal(reverted.payload.departmentId, source)
  assert.notEqual(reverted.payload.operationId, result.operationId)
  const restored = await anna.request('GET', org + '/users?departmentId=' + source, 200)
  assert.equal(restored.payload.data.some((person) => person.id === actors.boris.uid && person.is_primary), true)
  const protectedPath = org + '/departments/' + source
  const missing = await anna.request('PATCH', protectedPath, 428, { name: names.source })
  const stale = await anna.request('PATCH', protectedPath, 412, { name: names.source }, { 'If-Match': '"v1-00000000"' })
  assert.equal(missing.response.headers()['flexcrm-write-etag'], undefined)
  assert.equal(stale.response.headers()['flexcrm-write-etag'], undefined)
  for (const invalid of [null, 'malformed', 'W/"v1-00000000"', '"v1-00000000", "v2-00000000"']) {
    await page.route(url => url.pathname === protectedPath, async (route) => {
      try {
        const actual = await route.fetch()
        const headers = { ...actual.headers() }
        if (invalid === null) delete headers['flexcrm-write-etag']
        else headers['flexcrm-write-etag'] = invalid
        await route.fulfill({ response: actual, headers })
      } catch {
        faults.push('Department header fixture failed')
        await route.abort().catch(() => undefined)
      }
    }, { times: 1 })
    const [rejectedDetail] = await Promise.all([
      orgResponse(page, 'GET', protectedPath),
      page.getByRole('button', { name: names.source, exact: true }).click(),
    ])
    assert.equal(rejectedDetail.status(), 200)
    assert.equal(rejectedDetail.headers()['flexcrm-write-etag'], invalid ?? undefined)
    await page.getByRole('alert').last().waitFor()
    assert.equal(await page.getByRole('button', { name: 'Переместить отдел', exact: true }).count(), 0)
  }
  await page.getByRole('button', { name: names.source, exact: true }).click()
  await page.getByRole('heading', { name: names.source, exact: true }).waitFor()
  await verifyCreateRetries(anna)
  assert.deepEqual(faults, [])
  process.stdout.write(JSON.stringify({
    card: 'F1.3', mode, run, transfer: result.operationId, rollback: reverted.payload.operationId,
    previewAffectedProjects: preview.impact.affectedProjectIds, operations: observations,
  }) + '\n')
} finally {
  await browser.close()
}
