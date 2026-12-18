import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { mkdir, readFile, realpath, writeFile } from 'node:fs/promises'
import { join, relative, resolve } from 'node:path'
import { chromium } from 'playwright'

const {
  CRM_TEST_BASE_URL: origin, CRM_FIXTURE_MANIFEST: manifest, FLEXCRM_TEST_RUN_ID: run,
  FLEXCRM_PROFILE: profile, CRM_EVIDENCE_DIR: output, CRM_F21_STAGE: stage = 'candidate',
} = process.env
assert.equal(profile, 'm1-mvp')
assert.ok(['candidate', 'rollback'].includes(stage))
assert.match(origin ?? '', /^http:\/\/127\.0\.0\.1:[1-9]\d*$/)
assert.match(run ?? '', /^[a-f0-9]{8}$/)
const fixture = JSON.parse(await readFile(manifest, 'utf8'))
assert.equal(fixture.synthetic, true)
assert.equal(fixture.environment, 'testing')
assert.equal(fixture.run_id, run)
assert.equal(fixture.origins.local, origin)

// The stand seeds a visible task, a member role that can lose its assignment, and a distinct operator.
const scenario = fixture.messenger
assert.ok(scenario, 'Missing the live F2.1 Messenger fixture')
const { account, company, role, task, operatorRole, member: memberKey, operator: operatorKey } = scenario
const uuid = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/
for (const id of [account, company, role, task, operatorRole]) assert.match(id, uuid)
const member = fixture.actors[memberKey]
const operator = fixture.actors[operatorKey]
assert.notEqual(member.uid, operator.uid)
assert.notEqual(account, company)
await mkdir(output, { recursive: true })
assert.ok(relative(resolve(import.meta.dirname, '../..'), await realpath(output)).startsWith('../'))

const api = '/api/v1/'
const bootstrap = api + 'ui/bootstrap'
const discussions = api + 'comms/discussions'
const messages = discussions + '/task/' + task + '/messages'
const assignmentPath = api + 'access/assignments'
const screen = '/messenger/tasks?' + new URLSearchParams({ workspace: account, company, chat: task })
const nonce = randomUUID()
const body = 'S06 discussion ' + nonce
const evidence = { run, channel: null, operation: null, message: null, attempts: [], revoke: null, sockets: [] }
const browser = await chromium.launch()

async function login(actor) {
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
  assert.equal((await post('login', { email: actor.email, password: actor.password, device_name: 'S06 F2.1' })).identity_id, actor.uid)
  assert.equal((await post('switch-account', { account_id: account, company_id: company })).company_id, company)
  return context
}

async function credentials(page, expectedRole, url) {
  const [bootstrapResponse] = await Promise.all([
    page.waitForResponse((response) =>
      new URL(response.url()).pathname === bootstrap && response.request().headers()['flexcrm-company-id'] === company),
    page.goto(url),
  ])
  assert.equal(bootstrapResponse.status(), 200)
  const result = await bootstrapResponse.json()
  assert.equal(result.tenant.account_id, account)
  assert.equal(result.context.company_id, company)
  assert.equal(result.context.active_role_id, expectedRole)
  const authorization = await bootstrapResponse.request().headerValue('authorization')
  assert.match(authorization, /^Bearer /)
  return {
    Accept: 'application/json',
    Authorization: authorization,
    'FlexCrm-Company-Id': company,
    'FlexCrm-Active-Role': expectedRole,
  }
}

async function request(context, url, expected, headers, { method = 'GET', data, extra = {} } = {}) {
  const cookie = (await context.cookies(origin)).find((item) => item.name === 'XSRF-TOKEN')
  const response = await context.request.fetch(url, {
    method, data, maxRedirects: 0,
    headers: {
      ...headers, ...extra, Origin: origin,
      ...(method === 'GET' ? {} : {
        'X-XSRF-TOKEN': decodeURIComponent(cookie.value), 'Idempotency-Key': randomUUID(),
      }),
    },
  })
  assert.equal(response.status(), expected, method + ' ' + url.split('?')[0])
  if (method === 'GET' && url.includes('by-client-id')) assert.match(response.headers()['cache-control'], /no-store/)
  return response.status() === 204 ? null : response.json()
}

function isSubjectResolve(request, expectedRole) {
  if (new URL(request.url()).pathname !== discussions + '/resolve' || request.method() !== 'POST') return false
  const subject = request.postDataJSON()?.subject
  return subject?.type === 'task' && subject.id === task
    && request.headers()['flexcrm-active-role'] === expectedRole
    && request.headers()['flexcrm-company-id'] === company
}

function trackResolution(page, expectedRole) {
  const pending = new Set()
  const statuses = []
  page.on('request', (request) => {
    if (isSubjectResolve(request, expectedRole)) pending.add(request)
  })
  page.on('response', (response) => {
    if (isSubjectResolve(response.request(), expectedRole)) statuses.push(response.status())
  })
  page.on('requestfinished', (request) => pending.delete(request))
  page.on('requestfailed', (request) => pending.delete(request))
  return { pending, statuses }
}

async function waitDiscussion(page, target, tracked, from, label) {
  const retry = page.getByRole('button', { name: 'Повторить загрузку', exact: true })
  const outcome = await Promise.race([
    target.waitFor().then(() => 'ready'),
    retry.waitFor().then(() => 'retry'),
  ])
  if (outcome === 'ready') return
  const before = tracked.statuses.slice(from)
  assert.deepEqual(before, [503], 'Retry requires an initial same-subject authority outage')
  assert.equal(await page.getByTestId('composer-input').count(), 0)
  assert.equal(await page.getByTestId('message-list').count(), 0)
  const retryFrom = tracked.statuses.length
  await retry.click()
  await target.waitFor()
  assert.equal(tracked.statuses[retryFrom], 200, 'Recovery requires a fresh applied owner resolution')
  evidence.resolutionRecoveries.push({ label, before, after: tracked.statuses.slice(retryFrom) })
  await writeFile(join(output, 'resolution-recoveries.json'), JSON.stringify(evidence.resolutionRecoveries, null, 2) + '\n')
}

function subscribed(page) {
  const ready = Promise.withResolvers()
  page.on('websocket', (socket) => {
    if (!new URL(socket.url()).pathname.startsWith('/app/')) return
    socket.on('framereceived', ({ payload }) => {
      const frame = JSON.parse(payload.toString())
      if (frame.event === 'pusher_internal:subscription_succeeded' && frame.channel?.includes('.ent.')) ready.resolve(true)
    })
  })
  return ready.promise
}

async function rollback() {
  const context = await login(member)
  const page = await context.newPage()
  const requests = []
  page.on('request', (request) => {
    const path = new URL(request.url()).pathname
    if (path.startsWith(discussions) || path.startsWith('/api/v1/ui/workspace/thread')) requests.push(path)
  })
  await credentials(page, role, screen)
  await page.getByRole('alert').filter({ hasText: 'Обсуждение недоступно' }).waitFor()
  const opener = page.getByRole('button', { name: 'Открыть' }).first()
  await opener.click()
  await page.locator('[data-workspace-panel]').getByRole('alert').filter({ hasText: 'Обсуждение недоступно' }).waitFor()
  assert.equal(await page.getByTestId('composer-input').count(), 0)
  assert.equal(await page.getByTestId('message-list').count(), 0)
  assert.deepEqual(requests, [])
  await page.screenshot({ path: join(output, 'rollback.png'), animations: 'disabled' })
  await writeFile(join(output, 'rollback.json'), JSON.stringify({ run, visibleComposer: false, historyRequests: requests }) + '\n')
}

async function candidate() {
  const context = await login(member)
  const page = await context.newPage()
  const memberResolution = trackResolution(page, role)
  const pendingResolves = memberResolution.pending
  evidence.resolutionRecoveries = []
  const currentSubscription = subscribed(page)
  const active = new Set()
  page.on('websocket', (socket) => {
    if (!new URL(socket.url()).pathname.startsWith('/app/')) return
    socket.on('close', () => active.delete(socket))
    socket.on('framesent', ({ payload }) => {
      const frame = JSON.parse(payload.toString())
      if (frame.event !== 'pusher:subscribe' || !frame.data.channel.includes('.ent.')) return
      active.add(socket)
      evidence.sockets.push(active.size)
    })
  })
  const access = await credentials(page, role, screen)
  const composer = page.getByTestId('composer-input')
  const channelView = page.locator('.fx-chatom-channel')
  const sent = page.getByTestId('message-list').locator('[data-message-id]').filter({ hasText: body })
  await waitDiscussion(page, composer, memberResolution, 0, 'initial')
  evidence.channel = await channelView.getAttribute('data-channel-id')
  assert.match(evidence.channel, uuid)

  const history = page.getByTestId('message-list')
  const earlier = history.getByRole('button', { name: 'Load older messages' })
  await earlier.waitFor()
  await earlier.scrollIntoViewIfNeeded()
  const first = history.locator('[data-message-id]').first()
  const anchorId = await first.getAttribute('data-message-id')
  const anchor = history.locator('[data-message-id="' + anchorId + '"]')
  const baseline = await anchor.evaluate((row) => row.getBoundingClientRect().top - row.closest('[data-testid=message-list]').getBoundingClientRect().top)
  const before = await history.locator('[data-message-id]').count()
  await earlier.click()
  await page.waitForFunction(({ previous }) => document.querySelectorAll('[data-testid=message-list] [data-message-id]').length > previous, { previous: before })
  const after = await anchor.evaluate((row) => row.getBoundingClientRect().top - row.closest('[data-testid=message-list]').getBoundingClientRect().top)
  assert.ok(Math.abs(after - baseline) <= 3, 'Loading older history displaced the visible anchor')
  evidence.earlierPage = { anchorId, before, after: await history.locator('[data-message-id]').count() }
  const manager = await login(operator)
  const managerPage = await manager.newPage()
  const managerResolution = trackResolution(managerPage, operatorRole)
  const managerSubscription = subscribed(managerPage)
  const managerAccess = await credentials(managerPage, operatorRole, screen)
  await waitDiscussion(managerPage, managerPage.locator('.fx-chatom-channel[data-channel-id="' + evidence.channel + '"]'), managerResolution, 0, 'manager')
  const socketTimer = AbortSignal.timeout(10000)
  await Promise.race([
    Promise.all([currentSubscription, managerSubscription]),
    new Promise((_, reject) => socketTimer.addEventListener('abort', () => reject(new Error('Discussion subscriptions were not acknowledged')), { once: true })),
  ])
  const typing = managerPage.locator('.chatom-typing').filter({ hasText: 'печатает…' })
  await composer.fill('Набор текста')
  await typing.waitFor({ timeout: 10000 })
  await composer.clear()
  await typing.waitFor({ state: 'hidden' })
  evidence.typing = true

  // Pause only this author's confirmation reads. The other window still receives real events.
  let omitOutcome = true
  const resumeHistory = Promise.withResolvers()
  const committed = Promise.withResolvers()
  const releaseAck = Promise.withResolvers()
  const firstText = 'S06 first ' + nonce
  const secondText = 'S06 second ' + nonce
  evidence.confirmed = []
  await page.route('**' + messages + '**', async (route) => {
    const publication = route.request()
    const { pathname } = new URL(publication.url())
    if (pathname === messages + '/by-client-id' && omitOutcome) return route.abort('failed')
    if (pathname === messages && publication.method() === 'GET' && omitOutcome) {
      await resumeHistory.promise
      return route.abort('failed')
    }
    if (pathname !== messages || publication.method() !== 'POST') return route.continue()
    const payload = publication.postDataJSON()
    assert.match(payload.client_message_id, uuid)
    const result = await route.fetch({ maxRedirects: 0 })
    assert.equal(result.status(), 201)
    const posted = await result.json()
    assert.match(posted.id, uuid)
    assert.equal(posted.channel_id, evidence.channel)
    assert.equal(posted.client_message_id, payload.client_message_id)
    if (payload.body === firstText || payload.body === secondText) {
      evidence.confirmed.push({ operation: payload.client_message_id, id: posted.id })
      if (payload.body === firstText) {
        committed.resolve()
        await releaseAck.promise
      }
      return route.fulfill({ response: result })
    }
    assert.equal(payload.body, body)
    evidence.attempts.push(payload.client_message_id)
    if (evidence.message !== null) assert.equal(evidence.message, posted.id)
    evidence.message = posted.id
    return route.abort('failed')
  })
  const submit = page.getByTestId('composer-send')
  const preparationError = page.getByText('Could not prepare the message. Try again.', { exact: true })
  evidence.preparation = []

  async function submitPrepared(expectedText, label) {
    for (let attempt = 0; attempt < 2; attempt++) {
      const posted = Promise.withResolvers()
      const resolves = new Map()
      const preexisting = pendingResolves.size
      let posts = 0
      const observeRequest = (request) => {
        if (isSubjectResolve(request, role)) resolves.set(request, null)
        if (new URL(request.url()).pathname === messages && request.method() === 'POST') {
          posts++
          posted.resolve('posted')
        }
      }
      const observeResponse = (response) => {
        if (resolves.has(response.request())) resolves.set(response.request(), response.status())
      }
      page.on('request', observeRequest)
      page.on('response', observeResponse)
      let outcome = 'timeout'
      try {
        assert.equal(await composer.inputValue(), expectedText)
        await submit.click()
        if (attempt === 1) await preparationError.waitFor({ state: 'hidden' })
        outcome = await Promise.race([
          posted.promise,
          preparationError.waitFor({ state: 'visible' }).then(() => 'preparation-error'),
        ])
        if (outcome === 'posted') return

        // A pre-handoff authority outage leaves the original draft editable. Exercise the
        // real Send action once, only when this click's owner response proves that failure.
        assert.equal(attempt, 0, 'Repeated preparation error')
        assert.equal(preexisting, 0, 'Ambiguous concurrent resolve')
        assert.deepEqual([...resolves.values()], [503], 'Preparation error lacks a correlated authority outage')
        assert.equal(posts, 0, 'Cannot repeat a handed-off operation as a new send')
        assert.equal(await composer.inputValue(), expectedText)
        assert.equal(await submit.isEnabled(), true)
        assert.equal(await page.getByRole('button', { name: 'Retry' }).count(), 0)
      } finally {
        page.off('request', observeRequest)
        page.off('response', observeResponse)
        evidence.preparation.push({ label, attempt, outcome, posts, preexisting, resolveStatuses: [...resolves.values()] })
        await writeFile(join(output, 'preparation.json'), JSON.stringify(evidence.preparation, null, 2) + '\n')
      }
    }
  }

  await composer.fill(firstText)
  await submitPrepared(firstText, 'first')
  await Promise.race([
    committed.promise,
    new Promise((_, reject) => AbortSignal.timeout(10000).addEventListener('abort', () => reject(new Error('First send timed out')), { once: true })),
  ])
  await composer.fill(secondText)
  const firstAck = page.waitForResponse((response) =>
    new URL(response.url()).pathname === messages && response.request().method() === 'POST')
  releaseAck.resolve()
  assert.equal((await firstAck).status(), 201)
  await history.locator('[data-message-id="' + evidence.confirmed[0].id + '"]').waitFor()
  assert.equal(await composer.inputValue(), secondText)
  await submitPrepared(secondText, 'second')
  await page.waitForFunction(() => document.querySelector('[data-testid=composer-input]')?.value === '')
  assert.equal(evidence.confirmed.length, 2)
  assert.notEqual(evidence.confirmed[0].id, evidence.confirmed[1].id)
  await history.locator('[data-message-id="' + evidence.confirmed[1].id + '"]').waitFor()

  await composer.fill(body)
  const retry = sent.getByRole('button', { name: 'Retry' })
  for (let attempt = 0; attempt < 3; attempt++) {
    const failed = page.waitForEvent('requestfailed', (request) => new URL(request.url()).pathname === messages + '/by-client-id')
    if (attempt === 0) await submitPrepared(body, 'uncertain')
    else await retry.click()
    await failed
    await retry.waitFor()
    assert.equal(evidence.attempts.length, attempt + 1)
    assert.equal(await sent.count(), 1)
    assert.equal(await sent.getAttribute('data-message-id'), evidence.attempts[0])
  }
  assert.equal(new Set(evidence.attempts).size, 1)
  evidence.operation = evidence.attempts[0]
  assert.notEqual(evidence.message, evidence.operation)
  const peer = managerPage.getByTestId('message-list').locator('[data-message-id]').filter({ hasText: body })
  await peer.waitFor()
  assert.equal(await peer.getAttribute('data-message-id'), evidence.message)
  await page.screenshot({ path: join(output, 'optimistic-retry.png'), animations: 'disabled' })

  // Only a restored owner receipt can turn the persisted client key into a server ID.
  omitOutcome = false
  resumeHistory.resolve()
  const restored = page.waitForResponse((response) => {
    const url = new URL(response.url())
    return url.pathname === messages + '/by-client-id' && url.searchParams.get('client_message_id') === evidence.operation
  })
  const reloadFrom = memberResolution.statuses.length
  await page.reload()
  await waitDiscussion(page, composer, memberResolution, reloadFrom, 'reload')
  assert.equal((await restored).status(), 200)
  await sent.waitFor()
  assert.equal(await sent.count(), 1)
  assert.equal(await sent.getAttribute('data-message-id'), evidence.message)
  assert.equal(await retry.count(), 0)
  const receiptPath = messages + '/by-client-id?' + new URLSearchParams({ client_message_id: evidence.operation })
  const receipt = await request(context, receiptPath, 200, access)
  assert.equal(receipt.data.id, evidence.message)
  assert.equal(receipt.data.channel_id, evidence.channel)
  await page.locator('[data-last-read-message-id="' + evidence.message + '"]').waitFor({ state: 'attached' })
  await page.screenshot({ path: join(output, 'messenger.png'), animations: 'disabled' })

  const opener = page.getByRole('button', { name: 'Открыть' }).first()
  const freshDraft = 'S06 navigation ' + nonce
  await composer.fill(freshDraft)
  const panelFrom = memberResolution.statuses.length
  await opener.click()
  await waitDiscussion(page, page.locator('[data-workspace-panel] .fx-chatom-channel'), memberResolution, panelFrom, 'panel')
  await page.waitForFunction((text) => document.querySelector('[data-testid=composer-input]')?.value === text, freshDraft)
  assert.equal(await channelView.count(), 1)
  assert.equal(await channelView.getAttribute('data-channel-id'), evidence.channel)
  assert.equal(await sent.getAttribute('data-message-id'), evidence.message)
  await page.locator('[data-workspace-panel] [data-last-read-message-id="' + evidence.message + '"]').waitFor({ state: 'attached' })
  await page.screenshot({ path: join(output, 'task-panel.png'), animations: 'disabled' })
  const panelDraft = 'S06 panel ' + nonce
  await composer.fill(panelDraft)
  const returnFrom = memberResolution.statuses.length
  await page.keyboard.press('Escape')
  await page.locator('[data-workspace-panel]').waitFor({ state: 'detached' })
  await waitDiscussion(page, composer, memberResolution, returnFrom, 'return')
  await page.waitForFunction((text) => document.querySelector('[data-testid=composer-input]')?.value === text, panelDraft)
  assert.equal(await opener.evaluate((element) => element === document.activeElement), true)
  assert.ok(evidence.sockets.length > 0, 'No authorized realtime subscription observed')
  assert.ok(evidence.sockets.every((count) => count === 1), 'More than one discussion socket remained active')

  const preview = await request(manager, assignmentPath + '/preview', 200, managerAccess, {
    method: 'POST', data: { userId: member.uid, roleId: role, scope: 'company', change: 'revoke' },
  })
  assert.match(preview.assignmentId, uuid)
  assert.match(preview.ifMatch, /^"assignment-[0-9a-f]{64}"$/)
  await request(manager, assignmentPath + '?assignment_id=' + preview.assignmentId, 204, managerAccess, {
    method: 'DELETE', extra: { 'If-Match': preview.ifMatch },
  })
  evidence.revoke = preview.assignmentId
  await channelView.waitFor({ state: 'detached' })
  assert.equal(await composer.count(), 0)
  assert.equal(await sent.count(), 0)
  await page.screenshot({ path: join(output, 'after-revoke.png'), animations: 'disabled' })
  const denied = await request(context, messages, 403, access)
  assert.ok(!JSON.stringify(denied).includes(body))
  assert.ok(!('items' in denied) && !('data' in denied))
  await writeFile(join(output, 'observed.json'), JSON.stringify(evidence, null, 2) + '\n')
}

try {
  if (stage === 'rollback') await rollback()
  else await candidate()
} finally {
  await browser.close()
}
