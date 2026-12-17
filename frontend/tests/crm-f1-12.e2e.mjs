import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { mkdir, readFile, realpath } from 'node:fs/promises'
import { join, relative, resolve } from 'node:path'
import { chromium } from 'playwright'

const {
  CRM_TEST_BASE_URL: origin, CRM_TEST_MODE: mode, CRM_FIXTURE_MANIFEST: manifest,
  FLEXCRM_TEST_RUN_ID: run, FLEXCRM_PROFILE: profile, CRM_EVIDENCE_DIR: evidence,
} = process.env
assert.equal(profile, 'm1-mvp')
assert.equal(mode, 'local', 'The CompanyDrive SPA uses the local Workspace adapter.')
assert.match(origin, /^http:\/\/127\.0\.0\.1:[1-9]\d*$/)
assert.match(run, /^[a-f0-9]{8}$/)
const data = JSON.parse(await readFile(manifest, 'utf8'))
assert.ok(data.synthetic === true && data.environment === 'testing' && data.run_id === run)
assert.equal(data.origins.local, origin)
const { north, south, west, actors, reader, drives } = data
const { boris, anna } = actors
const admin = boris.childRole
const uuid = /^[a-f0-9]{8}-[a-f0-9]{4}-7[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/
for (const { account, company, database } of [north, south, west]) {
  assert.match(account, uuid)
  assert.match(company, uuid)
  assert.notEqual(account, company)
  assert.equal(database, 'acc_' + account.replaceAll('-', '').slice(0, 16) + '_sim_' + run + '_test')
}
assert.equal(north.account, south.account)
assert.notEqual(north.account, west.account)
assert.equal(new Set([north.company, south.company, west.company]).size, 3)
for (const id of [boris.uid, anna.uid, admin, reader, boris.role, anna.role]) assert.match(id, uuid)
assert.equal(new Set([admin, reader, boris.role, anna.role]).size, 4)
assert.notEqual(boris.uid, anna.uid)
const childDrives = drives.filter(drive => drive.company === south.company)
const parentDrive = drives.find(drive => drive.company === north.company)
assert.equal(childDrives.length, 2)
assert.ok(parentDrive)
assert.equal(new Set(drives.map(drive => drive.id)).size, 3)
for (const drive of drives) {
  assert.match(drive.id, uuid)
  assert.match(drive.name, /^S06-/)
}
await mkdir(evidence, { recursive: true })
assert.ok(relative(resolve(import.meta.dirname, '../..'), await realpath(evidence)).startsWith('../'))

const api = '/api/v1/'
const bootstrap = api + 'ui/bootstrap'
const workspace = api + 'ui/workspace/'
const assignments = api + 'access/assignments'
const screen = scope => '/drive/files?' + new URLSearchParams({ workspace: scope.account, company: scope.company })
const filename = 'S06-' + run + '.txt'
const bytes = Buffer.from('S06-private-' + randomUUID())
const forbidden = [filename, bytes.toString('base64'), ...drives.flatMap(({ id, name }) => [id, name])]
const operations = []
const faults = []
const browser = await chromium.launch()

async function login(actor) {
  assert.match(actor.email, /^[^@]+@s06\.test$/)
  const context = await browser.newContext({ baseURL: origin, viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' })
  context.setDefaultTimeout(15000)
  context.on('page', page => page.on('pageerror', error => faults.push(error.name)))
  const headers = { Origin: origin, Referer: origin + '/login', Accept: 'application/json' }
  const csrf = await context.request.get('/sanctum/csrf-cookie', { headers, maxRedirects: 0 })
  assert.equal(csrf.status(), 204)
  async function post(name, data) {
    const cookie = (await context.cookies(origin)).find(item => item.name === 'XSRF-TOKEN')
    assert.ok(cookie)
    const response = await context.request.post(api + 'auth/' + name, {
      headers: { ...headers, 'X-XSRF-TOKEN': decodeURIComponent(cookie.value), 'Idempotency-Key': randomUUID() },
      data, maxRedirects: 0,
    })
    assert.equal(response.status(), 200, name)
    return response.json()
  }
  const user = await post('login', { email: actor.email, password: actor.password, device_name: 'S06 F1.12' })
  assert.equal(user.identity_id, actor.uid)
  const scope = actor === actors.west ? west : north
  const binding = await post('switch-account', { account_id: scope.account, company_id: scope.company })
  assert.equal(binding.account_id, scope.account)
  assert.equal(binding.company_id, scope.company)
  return context
}

function waitFor(page, path, company, role) {
  return page.waitForResponse(response => {
    const headers = response.request().headers()
    return new URL(response.url()).pathname === path &&
      headers['flexcrm-company-id'] === company && (!role || headers['flexcrm-active-role'] === role)
  })
}

async function current(response, scope, role) {
  assert.equal(response.status(), 200)
  const { tenant, context } = await response.json()
  assert.equal(tenant.account_id, scope.account)
  assert.equal(context.company_id, scope.company)
  assert.equal(context.active_role_id, role)
  assert.ok(context.role_epoch > 0)
  return context
}

function absent(value, markers = forbidden) {
  const serialized = JSON.stringify(value)
  assert.ok(markers.every(marker => !serialized.includes(marker)), 'A closed workspace marker was disclosed')
}

function denied(body) {
  absent(body)
  for (const key of ['data', 'items', 'meta', 'count', 'total', 'next_cursor', 'name', 'url']) {
    assert.ok(!(key in body), 'Unexpected field on denied read: ' + key)
  }
}

async function clean(page) {
  absent(await page.evaluate(() => [document.body.innerText, localStorage, sessionStorage]))
  assert.equal(await page.getByTitle(filename, { exact: true }).count(), 0)
}

// Match the assertion and both scope headers actually sent by the SPA for this view.
async function driveView(page, actor, scope, role, allowed, navigate) {
  const [boot, view, listing] = await Promise.all([
    waitFor(page, bootstrap, scope.company),
    waitFor(page, workspace + 'view', scope.company, role),
    waitFor(page, workspace + 'drive', scope.company, role),
    navigate(),
  ])
  const active = await current(boot, scope, role)
  assert.equal(view.status(), 200)
  const state = await view.json()
  assert.equal(state.actor, actor.uid)
  assert.equal(state.company, scope.company)
  assert.equal(state.permissions.includes('files.objects.read'), allowed)
  assert.equal(listing.status(), allowed ? 200 : 403)
  const tree = await listing.json()
  await page.getByRole('heading', { name: 'Диск компании' }).waitFor()
  if (allowed) {
    absent(tree, [parentDrive.id, parentDrive.name])
    assert.ok(Array.isArray(tree.items))
  } else {
    absent(state)
    denied(tree)
    await page.getByRole('alert').first().waitFor()
    await clean(page)
  }
  const authorization = await view.request().headerValue('authorization')
  assert.ok(authorization?.startsWith('Bearer '))
  operations.push({ path: workspace + 'drive', status: listing.status(), actor: actor.uid, company: scope.company,
    role, epoch: active.role_epoch, rows: tree.items?.length ?? 0 })
  return { page, active, tree, headers: {
    Authorization: authorization, 'FlexCrm-Company-Id': scope.company, 'FlexCrm-Active-Role': role,
  } }
}

async function request(session, url, expected, { method = 'GET', body, headers = {} } = {}) {
  const result = await session.page.evaluate(async ({ url, method, body, headers }) => {
    if (method !== 'GET') {
      const csrf = document.cookie.split('; ').find(part => part.startsWith('XSRF-TOKEN='))
      headers['X-XSRF-TOKEN'] = decodeURIComponent(csrf.slice('XSRF-TOKEN='.length))
    }
    const response = await fetch(url, {
      method, headers, body: JSON.stringify(body), cache: 'no-store', credentials: 'same-origin', redirect: 'error',
    })
    return { status: response.status, type: response.headers.get('content-type'), cache: response.headers.get('cache-control'),
      operationId: response.headers.get('flexcrm-operation-id'), body: response.status === 204 ? null : await response.json() }
  }, { url, method, body, headers: {
    ...session.headers, Accept: 'application/json',
    ...(method === 'GET' ? {} : { 'Content-Type': 'application/json', 'Idempotency-Key': randomUUID() }), ...headers,
  } })
  const path = url.split('?')[0]
  assert.equal(result.status, expected, method + ' ' + path + ' returned ' + result.status)
  if (expected !== 204) assert.match(result.type, /^application\/(?:problem\+)?json\b/)
  if (expected >= 400) denied(result.body)
  if (expected === 200) assert.match(result.cache, /no-store/)
  operations.push({ path, method, status: result.status, company: session.headers['FlexCrm-Company-Id'],
    role: session.headers['FlexCrm-Active-Role'], operationId: result.operationId })
  return result.body
}

function collection(session, status, cursor) {
  const params = new URLSearchParams({ per_page: '1' })
  if (cursor !== undefined) params.set('cursor', cursor)
  return request(session, api + 'drives?' + params, status)
}

async function visibleDrives(session) {
  const first = await collection(session, 200)
  const cursor = first.meta.next_cursor
  assert.ok(typeof cursor === 'string' && cursor.length > 0 && cursor.length <= 2048)
  const second = await collection(session, 200, cursor)
  assert.equal(second.meta.next_cursor, null)
  for (const page of [first, second]) {
    assert.equal(page.meta.per_page, 1)
    assert.equal(page.data.length, 1)
    absent(page, [parentDrive.id, parentDrive.name])
    const expected = childDrives.find(drive => drive.id === page.data[0].id)
    assert.ok(expected)
    const { id, name, profile, status } = expected
    assert.deepEqual(page.data[0], { id, name, profile, status })
  }
  const ids = [first.data[0].id, second.data[0].id]
  assert.deepEqual(ids, childDrives.map(drive => drive.id).sort())
  operations.push({ visible: ids, rows: ids.length, fields: Object.keys(first.data[0]).sort() })
  return cursor
}

async function upload({ page, tree }) {
  await page.getByRole('button', { name: 'Добавить', exact: true }).click()
  const [chooser] = await Promise.all([
    page.waitForEvent('filechooser'),
    page.getByText('Файл', { exact: true }).click(),
  ])
  const [created, listing] = await Promise.all([
    waitFor(page, workspace + 'upload', south.company, admin),
    waitFor(page, workspace + 'drive', south.company, admin),
    chooser.setFiles({ name: filename, mimeType: 'text/plain', buffer: bytes }),
  ])
  assert.equal(created.status(), 200)
  const { id } = await created.json()
  const command = created.request().postDataJSON()
  assert.equal(command.operation, id)
  assert.equal(command.parent, tree.id)
  assert.equal(listing.status(), 200)
  const result = await listing.json()
  absent(result, [parentDrive.id, parentDrive.name])
  assert.equal(result.items.length, tree.items.length + 1)
  assert.ok(result.items.some(item => item.id === id && item.name === filename && item.kind === 'file'))
  forbidden.push(id, tree.id)
  await page.getByTitle(filename, { exact: true }).waitFor()
  absent(await page.evaluate(() => document.body.innerText), [parentDrive.name, parentDrive.id])
  await page.screenshot({ path: join(evidence, 'child-drive.png'), animations: 'disabled' })
  operations.push({ path: workspace + 'upload', status: 200, file: id, rows: result.items.length })
  return id
}

async function download(page, id) {
  const [download, response] = await Promise.all([
    page.waitForEvent('download'),
    waitFor(page, workspace + 'download', south.company, admin),
    page.getByTitle(filename, { exact: true }).click(),
  ])
  assert.equal(response.status(), 200)
  assert.equal(response.request().postDataJSON().id, id)
  const key = await response.request().headerValue('idempotency-key')
  assert.ok(key)
  assert.equal(download.suggestedFilename(), filename)
  assert.ok(bytes.equals(await readFile(await download.path())), 'Downloaded contents differ')
  await download.delete()
  operations.push({ path: workspace + 'download', status: 200, file: id, verifiedBytes: bytes.length })
  return { method: 'POST', body: { id }, headers: { 'Idempotency-Key': key } }
}

async function switchRole(page, active, role) {
  const target = active.switchable_roles.find(item => item.role_id === role)
  assert.ok(target)
  await page.getByRole('button', { name: 'Меню профиля' }).click()
  const [change, boot] = await Promise.all([
    waitFor(page, api + 'auth/switch-role', south.company, active.active_role_id),
    waitFor(page, bootstrap, south.company, role),
    page.getByRole('button', { name: target.name, exact: true }).click(),
  ])
  assert.equal(change.status(), 200)
  const result = await change.json()
  assert.equal(result.active_role_id, role)
  assert.equal(result.company_id, south.company)
  const after = await current(boot, south, role)
  assert.ok(after.role_epoch > active.role_epoch)
  assert.ok(after.role_epoch >= result.session_epoch)
  operations.push({ path: api + 'auth/switch-role', status: 200, role, epoch: after.role_epoch })
  return after
}

// Only the delivery of this genuine child listing is delayed. Switch roles in a
// sibling tab, then move the waiting tab to the parent without reloading the SPA.
async function delayedRead(first, file, replay, cursor) {
  const tab = await first.page.context().newPage()
  const held = Promise.withResolvers()
  const release = Promise.withResolvers()
  const finished = Promise.withResolvers()
  const timeout = setTimeout(() => held.reject(new Error('Child drive response did not arrive')), 15000)
  await tab.route('**' + workspace + 'drive', async route => {
    try {
      const response = await route.fetch({ timeout: 10000, maxRedirects: 0 })
      assert.equal(response.status(), 200)
      assert.equal(route.request().headers()['flexcrm-active-role'], admin)
      assert.equal(route.request().headers()['flexcrm-company-id'], south.company)
      const result = await response.json()
      assert.ok(result.items.some(item => item.id === file && item.name === filename))
      held.resolve()
      await release.promise
      await route.fulfill({ response })
      finished.resolve()
    } catch (error) {
      held.reject(error)
      finished.resolve(error)
    }
  }, { times: 1 })

  let parent
  let monitor
  try {
    const [boot] = await Promise.all([
      waitFor(tab, bootstrap, south.company), tab.goto(screen(south)), held.promise,
    ])
    const before = await current(boot, south, admin)
    assert.equal(before.role_epoch, first.active.role_epoch)
    await switchRole(first.page, first.active, reader)
    await collection(first, 403, cursor)
    await request(first, workspace + 'download', 409, replay)
    await first.page.getByTitle(filename, { exact: true }).waitFor({ state: 'hidden' })
    await clean(first.page)
    await tab.getByRole('button', { name: /Юг/ }).click()
    parent = await driveView(tab, boris, north, boris.role, false,
      () => tab.getByText('Север', { exact: true }).click())
    monitor = await tab.evaluateHandle(name => {
      let exposed = false
      const observer = new MutationObserver(() => {
        if (document.body.textContent.includes(name)) exposed = true
      })
      observer.observe(document.body, { childList: true, subtree: true, characterData: true })
      return () => {
        observer.disconnect()
        return exposed
      }
    }, filename)
  } finally {
    clearTimeout(timeout)
    release.resolve()
  }
  const error = await finished.promise
  if (error) throw error
  await collection(parent, 403)
  await collection(parent, 403, cursor)
  await request(parent, workspace + 'download', 403, replay)
  await clean(tab)
  assert.equal(await monitor.evaluate(stop => stop()), false)
  await monitor.dispose()
  operations.push({ delayedChildListing: 'discarded', parent: north.company, rows: 0, repeatedDownloadKey: 'denied' })

  const back = await driveView(tab, boris, south, reader, false, () => tab.goBack())
  await collection(back, 403, cursor)
  const restored = await switchRole(tab, back.active, admin)
  const session = await driveView(first.page, boris, south, admin, true, () => first.page.goto(screen(south)))
  assert.equal(restored.role_epoch, session.active.role_epoch)
  await collection(session, 422, cursor)
  operations.push({ rollback: true, oldCursor: 422, epoch: restored.role_epoch })
  const restoredRead = await download(first.page, file)
  await tab.close()
  return { session, restoredRead }
}

async function otherAccount(cursor) {
  const context = await login(actors.west)
  const page = await context.newPage()
  const [boot] = await Promise.all([waitFor(page, bootstrap, west.company), page.goto(screen(west))])
  await current(boot, west, actors.west.role)
  const authorization = await boot.request().headerValue('authorization')
  assert.ok(authorization?.startsWith('Bearer '))
  const session = { page, headers: {
    Authorization: authorization, 'FlexCrm-Company-Id': west.company, 'FlexCrm-Active-Role': actors.west.role,
  } }
  await collection(session, 403, cursor)
  await clean(page)
  await context.close()
}

async function revoke(manager, session, replay, cursor) {
  const preview = await request(manager, assignments + '/preview', 200, { method: 'POST', body: {
    userId: boris.uid, roleId: admin, scope: 'company', change: 'revoke',
  } })
  assert.match(preview.ifMatch, /^"assignment-[0-9a-f]{64}"$/)
  assert.match(preview.assignmentId, uuid)
  await request(manager, assignments + '?assignment_id=' + preview.assignmentId, 204, {
    method: 'DELETE', headers: { 'If-Match': preview.ifMatch },
  })
  await collection(session, 403, cursor)
  await collection(session, 403)
  await request(session, workspace + 'download', 409, replay)
  const restricted = await driveView(session.page, boris, south, reader, false, () => session.page.reload())
  assert.ok(!restricted.active.switchable_roles.some(role => role.role_id === admin))
  await collection(restricted, 403)
  await request(restricted, workspace + 'download', 403, replay)
  await restricted.page.screenshot({ path: join(evidence, 'after-revoke.png'), animations: 'disabled' })
  operations.push({ revoked: preview.assignmentId, visible: [], rows: 0 })
}

try {
  const member = await login(boris)
  const page = await member.newPage()
  const first = await driveView(page, boris, south, admin, true, () => page.goto(screen(south)))
  const file = await upload(first)
  const replay = await download(page, file)
  const cursor = await visibleDrives(first)
  await collection(first, 422, 'invalid-cursor')
  const { session, restoredRead } = await delayedRead(first, file, replay, cursor)
  const fresh = await visibleDrives(session)
  assert.ok(fresh !== cursor)
  const operator = await login(anna)
  const control = await operator.newPage()
  const manager = await driveView(control, anna, south, anna.role, false, () => control.goto(screen(south)))
  await collection(manager, 403, fresh)
  await revoke(manager, session, restoredRead, fresh)
  await otherAccount(fresh)
  assert.deepEqual(faults, [])
  process.stdout.write(JSON.stringify({ card: 'F1.12', run, mode, operations,
    rollback: 'fresh child read only, old cursor rejected', afterRevoke: 'denied' }) + '\n')
} finally {
  await browser.close()
}
