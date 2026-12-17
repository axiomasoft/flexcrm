import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { readFile } from 'node:fs/promises'
import { setTimeout as delay } from 'node:timers/promises'
import { chromium } from 'playwright'

const {
  CRM_TEST_BASE_URL: origin, CRM_TEST_MODE: mode, CRM_FIXTURE_MANIFEST: manifest,
  FLEXCRM_TEST_RUN_ID: run, FLEXCRM_PROFILE: profile,
} = process.env
assert.ok(['local', 'product'].includes(mode) && profile === 'm1-mvp')
assert.match(origin, /^http:\/\/127\.0\.0\.1:[1-9]\d*$/)
assert.match(run, /^[a-f0-9]{8}$/)
const data = JSON.parse(await readFile(manifest, 'utf8'))
assert.ok(data.synthetic && data.environment === 'testing' && data.run_id === run)
assert.equal(data.origins[mode], origin)
assert.notEqual(data.origins.local, data.origins.product)
const { north, south, west, actors, objects } = data
const uuid = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/
assert.equal(north.account, south.account)
assert.notEqual(north.account, west.account)
assert.equal(new Set([north.company, south.company, west.company]).size, 3)
for (const { account, company, database } of [north, south, west]) {
  assert.match(account, uuid)
  assert.match(company, uuid)
  assert.equal(database, `acc_${account.replaceAll('-', '').slice(0, 16)}_sim_${run}_test`)
}
for (const actor of [actors.anna, actors.west]) {
  assert.match(actor.email, /^[^@]+@[^@]+\.test$/)
  assert.match(actor.role, uuid)
}
assert.match(actors.anna.second, uuid)
assert.notEqual(actors.anna.second, actors.anna.role)
assert.match(objects.northTitle, /^S06-/)
assert.match(objects.westTitle, /^S06-/)

const local = mode === 'local'
const bootstrap = '/api/v1/ui/bootstrap'
const change = '/api/v1/auth/switch-role'
const workspace = '/api/v1/ui/workspace'
// The Central alias shares this URI. Confirm the registered CRM boundary as well as the live receipt.
const access = await readFile(new URL('../../apps/crm/routes/api_access.php', import.meta.url), 'utf8')
assert.ok(access.includes("middleware(['api', AccessHttp::class])"))
assert.ok(access.includes("Route::post('auth/switch-role', SwitchRoleController::class)"))
for (const file of ['../../docker/dev/edge-nginx.conf', '../../compose.prod.yaml']) {
  const edge = await readFile(new URL(file, import.meta.url), 'utf8')
  for (const path of [change, bootstrap]) {
    const location = edge.split('location = ' + path + ' {')[1]?.split(/\n\s*}/)[0]
    assert.ok(location?.includes('crm-http:8080') && !location.includes('central-http:8080'))
  }
}
const checks = []
const browser = await chromium.launch()
const pageErrors = []
const requests = []

async function open(actor, scope) {
  const context = await browser.newContext({
    baseURL: origin, viewport: { width: 1440, height: 900 }, serviceWorkers: 'block',
  })
  context.setDefaultTimeout(12000)
  await context.route('**/*', route =>
    new URL(route.request().url()).origin === origin ? route.continue() : route.abort())
  const headers = { Origin: origin, Referer: origin + '/login', Accept: 'application/json' }
  const csrf = await context.request.get('/sanctum/csrf-cookie', { headers, maxRedirects: 0 })
  assert.equal(csrf.status(), 204)
  async function post(url, body) {
    const cookie = (await context.cookies(origin)).find(c => c.name === 'XSRF-TOKEN')
    assert.ok(cookie)
    const response = await context.request.post(url, {
      headers: { ...headers, 'X-XSRF-TOKEN': decodeURIComponent(cookie.value), 'Idempotency-Key': randomUUID() },
      maxRedirects: 0, data: body,
    })
    assert.equal(response.status(), 200, url)
    return response.json()
  }
  const login = await post('/api/v1/auth/login', {
    email: actor.email, password: actor.password, device_name: 'S06 F1.9',
  })
  assert.ok(login.accounts.some(a => a.account_id === scope.account))
  // Central selects the account. CRM authorizes the secondary company on bootstrap.
  const primary = scope === south ? north : scope
  const binding = await post('/api/v1/auth/switch-account', {
    account_id: scope.account, company_id: primary.company,
  })
  assert.ok(binding.assertion && binding.account_id === scope.account && binding.company_id === primary.company)
  headers.Authorization = 'Bearer ' + binding.assertion
  headers['FlexCrm-Company-Id'] = scope.company
  const active = await context.request.get(bootstrap, { headers, maxRedirects: 0 })
  assert.equal(active.status(), 200)
  const initial = (await active.json()).context
  assert.equal(initial.company_id, scope.company)
  if (scope === north && initial.active_role_id !== actor.role) {
    headers['FlexCrm-Active-Role'] = initial.active_role_id
    await post(change, { company_id: scope.company, role_id: actor.role })
  }

  await context.addInitScript(() => {
    const channels = window.workspaceChannels = { opened: 0, closed: 0, activeAtBootstrap: [] }
    const original = window.fetch
    window.fetch = function (...args) {
      if (args[0] === '/api/v1/ui/bootstrap') channels.activeAtBootstrap.push(channels.opened - channels.closed)
      return original.apply(this, args)
    }
    window.BroadcastChannel = class extends BroadcastChannel {
      constructor(name) {
        super(name)
        if (name === 'flexcrm.workspace.v1') channels.opened++
      }
      set onmessage(handler) {
        if (handler && this.name === 'flexcrm.workspace.v1') window.firstHint ??= handler
        super.onmessage = handler
      }
      close() {
        if (this.name === 'flexcrm.workspace.v1') channels.closed++
        return super.close()
      }
    }
  })
  const page = await context.newPage()
  page.on('pageerror', error => pageErrors.push(error.name))
  page.on('request', request => {
    const url = new URL(request.url())
    if (url.pathname.startsWith('/api/')) requests.push(url.pathname)
  })
  const params = new URLSearchParams({ workspace: scope.account, company: scope.company })
  const ready = page.waitForResponse(response => response.url() === origin + bootstrap &&
    response.request().headers()['flexcrm-company-id'] === scope.company)
  await page.goto('/work/tasks?' + params)
  const response = await ready
  assert.equal(response.status(), 200)
  const { tenant, context: current } = await response.json()
  assert.equal(current.company_id, scope.company)
  assert.equal(tenant.account_id, scope.account)
  await page.getByRole('button', { name: 'Меню профиля' }).waitFor()
  if (!local) {
    await page.getByText('Действие недоступно в этой рабочей области.', { exact: true }).first().waitFor()
    assert.equal(await page.getByRole('button', { name: 'Создать', exact: true }).count(), 0)
  }
  checks.push({ operation: 'org.ui.bootstrap', status: 200, scope: scope === north ? 'north' : scope === south ? 'south' : 'west' })
  return { context, page, current }
}

async function checkChannels(page) {
  const counts = await page.evaluate(() => window.workspaceChannels)
  assert.deepEqual(counts.activeAtBootstrap, [0, 0])
  assert.equal(counts.opened, local ? 2 : 0)
  assert.equal(counts.closed, local ? 1 : 0)
  if (local) {
    const hint = { company: north.company, change: 'task' }
    const before = requests.filter(url => url === workspace + '/view').length
    await page.evaluate(data => window.firstHint({ data }), hint)
    await delay(100)
    assert.equal(requests.filter(url => url === workspace + '/view').length, before)
    const tab = await page.context().newPage()
    await tab.goto(origin + '/runtime-config.json')
    const invalidation = page.waitForResponse(origin + workspace + '/view')
    await tab.evaluate(data => {
      const sender = new BroadcastChannel('flexcrm.workspace.v1')
      sender.postMessage(data)
      sender.close()
    }, hint)
    assert.equal((await invalidation).status(), 200)
    await tab.close()
  }
  checks.push({ operation: 'workspace.channel', ...counts })
}

async function logout(page, context) {
  const user = page.getByRole('button', { name: 'Меню профиля' })
  const exit = page.getByRole('button', { name: 'Выйти' })
  if (!await exit.isVisible()) await user.click()
  await context.clearCookies({ name: 'XSRF-TOKEN' })
  const [csrf, revoked] = await Promise.all([
    page.waitForResponse(origin + '/sanctum/csrf-cookie'),
    page.waitForResponse(origin + '/api/v1/auth/logout'),
    exit.click(),
  ])
  assert.equal(csrf.status(), 204)
  assert.equal(revoked.status(), 204)
  assert.equal(revoked.request().method(), 'POST')
  await page.waitForURL(url => url.pathname === '/login')
  const me = page.waitForResponse(origin + '/api/v1/auth/me')
  await page.reload()
  assert.equal((await me).status(), 401)
  assert.equal(requests.filter(url => url === '/api/v1/auth/logout').length, 1)
  checks.push({ operation: 'auth.logout', csrf: 204, status: 204, reload: 401 })
}

async function switchRole(page, current) {
  const next = current.switchable_roles.find(role => role.role_id === actors.anna.second)
  assert.ok(next && current.active_role_id === actors.anna.role)
  const release = Promise.withResolvers()
  const held = Promise.withResolvers()
  const settled = Promise.withResolvers()
  try {
    if (local) {
      await page.getByText(objects.northTitle, { exact: true }).first().waitFor()
      await page.route(origin + workspace + '/view', async route => {
        try {
          const response = await route.fetch({ timeout: 8000, maxRedirects: 0 })
          held.resolve(response)
          await Promise.all([release.promise, delay(2000)])
          await route.fulfill({ response }).catch(() => {}) // The scope may already have aborted.
        } catch (error) {
          held.reject(error)
        } finally {
          settled.resolve()
        }
      }, { times: 1 })
      const started = page.waitForRequest(origin + workspace + '/view')
      await page.getByPlaceholder('Поиск по задачам').fill('S06-')
      await started
      const old = await held.promise
      assert.equal(old.status(), 200)
      assert.ok((await old.json()).tasks.some(task => task.title === objects.northTitle))
    }

    // Drop a real committed response. A second click must recover the same receipt.
    const committed = Promise.withResolvers()
    await page.route(origin + change, async route => {
      try {
        committed.resolve(await route.fetch({ maxRedirects: 0, timeout: 8000 }))
      } catch (error) {
        committed.reject(error)
      } finally {
        await route.abort()
      }
    }, { times: 1 })
    await page.getByRole('button', { name: 'Меню профиля' }).click()
    const target = page.getByRole('button', { name: next.name, exact: true })
    const failure = page.waitForEvent('requestfailed', request => request.url() === origin + change)
    await target.click()
    const lost = await failure
    const receipt = await committed.promise
    assert.equal(receipt.status(), 200)
    const key = lost.headers()['idempotency-key']
    assert.match(key, uuid)
    const [replay, reload] = await Promise.all([
      page.waitForResponse(origin + change),
      page.waitForResponse(origin + bootstrap),
      target.click(),
    ])
    assert.equal(replay.status(), 200)
    assert.equal(replay.request().method(), 'POST')
    assert.equal(replay.request().headers()['idempotency-key'], key)
    assert.equal(replay.request().headers()['flexcrm-active-role'], current.active_role_id)
    assert.deepEqual(replay.request().postDataJSON(), { company_id: north.company, role_id: next.role_id })
    const result = await replay.json()
    assert.deepEqual(result, await receipt.json())
    assert.equal(result.active_role_id, next.role_id)
    assert.ok(Number.isInteger(result.session_epoch) && result.role_revision > 0)
    assert.equal(reload.status(), 200)
    assert.equal(reload.request().headers()['flexcrm-active-role'], next.role_id)
    const after = (await reload.json()).context
    assert.equal(after.active_role_id, next.role_id)
    assert.equal(after.company_id, north.company)
    checks.push({ operation: 'access.switch_role', status: 200, key, replay: true, sessionEpoch: result.session_epoch })

    await page.getByText(objects.northTitle, { exact: true }).first().waitFor({ state: 'hidden' })
    if (local) {
      await page.evaluate(marker => {
        window.stale = false
        new MutationObserver(() => {
          if (document.body.textContent.includes(marker)) window.stale = true
        }).observe(document.body, { childList: true, subtree: true, characterData: true })
      }, objects.northTitle)
      release.resolve()
      await settled.promise
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))))
      assert.equal(await page.evaluate(() => window.stale), false)
      checks.push({ operation: 'workspace.view', delayedResponseHidden: true })
    }
  } finally {
    release.resolve()
  }
}

try {
  const { page, context, current } = await open(actors.anna, north)
  for (const [url, status] of [
    [change, 405], [change + '/missing', 404], ['/api/v1/ui/missing', 404],
    ['/internal/v1/collaboration/hub/load', 403], ['/storage/private', 403],
  ]) {
    const response = await context.request.get(url, { maxRedirects: 0 })
    assert.equal(response.status(), status, url)
    checks.push({ method: 'GET', url, status })
  }
  await switchRole(page, current)
  await checkChannels(page)
  await logout(page, context)
  await context.close()
  for (const [scope, actor] of [[south, actors.anna], [west, actors.west]]) {
    const other = await open(actor, scope)
    if (local) {
      const expected = scope === west ? objects.westTitle : 'S06-South-' + run
      await other.page.getByText(expected, { exact: true }).first().waitFor()
    }
    assert.equal(await other.page.getByText(objects.northTitle, { exact: true }).count(), 0)
    await other.context.close()
  }
  assert.deepEqual(pageErrors, [])
  const localRequests = requests.filter(url => url.startsWith(workspace)).length
  assert.equal(localRequests > 0, local)
  assert.equal(requests.filter(path => path === change).length, 2)
  console.log(JSON.stringify({ run, mode, localRequests, checks }))
} finally {
  await browser.close()
}
