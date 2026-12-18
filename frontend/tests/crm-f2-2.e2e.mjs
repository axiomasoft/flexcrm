import assert from 'node:assert/strict'
import { createHash, randomUUID } from 'node:crypto'
import { mkdir, readFile, realpath, writeFile } from 'node:fs/promises'
import { join, relative, resolve } from 'node:path'
import { chromium, errors } from 'playwright'

const {
  CRM_TEST_BASE_URL: origin, CRM_FIXTURE_MANIFEST: manifest, FLEXCRM_TEST_RUN_ID: run,
  FLEXCRM_PROFILE: profile, CRM_EVIDENCE_DIR: output, CRM_F22_STAGE: stage = 'candidate',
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

const { account, company, role, owner } = fixture.projects
const actor = fixture.actors[owner]
const uuid = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/
for (const id of [account, company, role, actor.uid]) assert.match(id, uuid)
await mkdir(output, { recursive: true })
assert.ok(relative(resolve(import.meta.dirname, '../..'), await realpath(output)).startsWith('../'))
const api = '/api/v1/'
const bootstrap = api + 'ui/bootstrap'
const projects = api + 'tasks/projects'
const screen = '/work/projects?' + new URLSearchParams({ workspace: account, company })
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
  assert.equal((await post('login', { email: actor.email, password: actor.password, device_name: 'S06 F2.2' })).identity_id, actor.uid)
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

try {
  const context = await login(actor)
  const page = await context.newPage()
  const records = []
  const title = 'Проект ' + randomUUID().slice(0, 8)
  const code = 'S06-' + randomUUID().slice(0, 8).toUpperCase()
  const exact = (name) => page.getByRole('button', { name, exact: true })
  const panel = page.locator('[data-workspace-panel]').last()
  const matches = (method, path) => (r) => r.request().method() === method && new URL(r.url()).pathname === path
  const listing = page.waitForResponse(matches('GET', projects))
  const access = await credentials(page, role, screen)
  const initial = await listing
  if (stage === 'rollback') {
    const listBody = await initial.json().catch(() => null)
    const listCode = listBody?.error_code ?? listBody?.code
    const listRequest = initial.request()
    const receipt = {
      status: initial.status(),
      code: typeof listCode === 'string' && /^[a-z0-9._-]{1,96}$/.test(listCode) ? listCode : null,
      companyMatches: await listRequest.headerValue('flexcrm-company-id') === company,
      roleMatches: await listRequest.headerValue('flexcrm-active-role') === role,
    }
    await writeFile(join(output, 'f2-2-rollback-list.json'), JSON.stringify(receipt, null, 2))
    assert.equal(initial.status(), 200, receipt.code ?? 'Project list unavailable')
    assert.ok(receipt.companyMatches && receipt.roleMatches)
    const previous = fixture.projects.rollback
    assert.ok(previous?.body && previous.key)
    assert.match(previous.id, uuid)
    assert.match(previous.operation_id, uuid)
    const listed = listBody.data
    assert.ok(listed.some((project) => project.id === previous.id))
    await exact(previous.body.name).waitFor()
    assert.equal(await exact('Создать проект').count(), 0)

    const csrf = (await context.cookies(origin)).find((cookie) => cookie.name === 'XSRF-TOKEN')
    assert.ok(csrf)
    const send = (method, path, key, data) => context.request.fetch(path, {
      method, data, maxRedirects: 0,
      headers: { ...access, Origin: origin, 'X-XSRF-TOKEN': decodeURIComponent(csrf.value), 'Idempotency-Key': key },
    })
    const replay = await send('POST', projects, previous.key, previous.body)
    assert.equal(replay.status(), 201)
    const replayed = (await replay.json()).data
    assert.equal(replayed.id, previous.id)
    assert.equal(replayed.operation_id, previous.operation_id)
    const conflict = await send('POST', projects, previous.key, { ...previous.body, name: previous.body.name + ' изменён' })
    assert.equal(conflict.status(), 409)
    const refused = await send('POST', projects, randomUUID(), { ...previous.body, code, name: title })
    assert.equal(refused.status(), 503)
    const denied = await refused.json()
    assert.equal(denied.error_code ?? denied.code, 'projects.creation_disabled')
    const detail = projects + '/' + previous.id
    const before = await context.request.get(detail, { headers: access })
    assert.equal(before.status(), 200)
    const project = (await before.json()).data
    assert.equal(project.company_id, company)
    assert.equal(project.provisioning_state, 'degraded')
    assert.equal(project.operation_id, previous.operation_id)
    const retried = await send('PATCH', detail, randomUUID(), { expectedVersion: project.version, retryOperationId: previous.operation_id })
    assert.equal(retried.status(), 204)
    const after = await context.request.get(detail, { headers: access })
    assert.equal(after.status(), 200)
    assert.equal((await after.json()).data.operation_id, previous.operation_id)
    const finalList = await context.request.get(projects, { headers: access })
    assert.equal(finalList.status(), 200)
    assert.deepEqual((await finalList.json()).data.map((project) => project.id), listed.map((project) => project.id))
    await page.screenshot({ path: join(output, 'f2-2-rollback.png') })
    await writeFile(join(output, 'f2-2-rollback.json'), JSON.stringify({ run, project: previous.id,
      operation: previous.operation_id, newCreation: refused.status(), replay: replay.status(),
      conflict: conflict.status(), retry: retried.status(), retainedProjects: listed.length }))
  } else {
    assert.equal(initial.status(), 200)
    await page.route('**' + projects, async (route) => {
      if (route.request().method() !== 'POST') return route.continue()
      // Drop the first browser reply only after the actual owner has committed.
      const answer = await route.fetch({ maxRedirects: 0 })
      const payload = await answer.json()
      if (answer.status() !== 201) {
        const problem = { status: answer.status(), code: payload.error_code ?? payload.code, title: payload.title }
        await writeFile(join(output, 'f2-2-create-failed.json'), JSON.stringify(problem))
        assert.equal(answer.status(), 201, JSON.stringify(problem))
      }
      const key = await route.request().headerValue('idempotency-key')
      assert.ok(key)
      const { data } = payload
      records.push({ key, bytes: route.request().postData(), data })
      if (records.length === 1) return route.abort('failed')
      await route.fulfill({ response: answer })
    })
    const member = fixture.actors.boris
    assert.match(member.uid, uuid)
    assert.match(member.role, uuid)
    assert.notEqual(member.uid, actor.uid)
    const roster = page.waitForResponse(matches('GET', api + 'org/users'))
    await exact('Создать проект').click()
    await page.getByLabel('Название проекта').fill(title)
    await page.getByLabel('Код проекта').fill(code)
    await page.getByLabel('Цель', { exact: true }).fill('Проверка рабочих областей')
    await exact('Далее').click()
    await page.getByText('Участники и доступ', { exact: false }).waitFor()
    const directory = await roster
    assert.equal(directory.status(), 200)
    const person = (await directory.json()).data.find((item) => item.id === member.uid && item.status === 'active')
    assert.ok(person?.full_name)
    const members = page.getByRole('dialog').getByLabel('Участники', { exact: true })
    const memberInput = members.locator('input:enabled')
    const searchResponse = page.waitForResponse((response) =>
      matches('GET', api + 'org/users')(response) && new URL(response.url()).searchParams.get('q') === person.full_name)
    await members.click()
    await memberInput.fill(person.full_name)
    assert.equal((await searchResponse).status(), 200)
    try {
      await page.getByRole('listbox').getByRole('option', { name: person.full_name, exact: true }).click()
    } catch (failure) {
      await page.screenshot({ path: join(output, 'f2-2-roster-failed.png') })
      throw failure
    }
    await members.getByText(person.full_name, { exact: true }).filter({ visible: true }).waitFor()
    await exact('Далее').click()
    await page.getByRole('dialog').getByRole('button', { name: 'Создать проект', exact: true }).click()
    await exact('Повторить создание').click()
    await panel.getByText('Подготовка рабочих областей').waitFor()
    assert.equal(records.length, 2)
    assert.deepEqual(records[0], records[1])
    const { data: created, bytes, key } = records[0]
    assert.match(key, uuid)
    assert.deepEqual(JSON.parse(bytes).memberRefs, [{ userId: member.uid, role: 'project_member' }])
    const digest = createHash('sha256').update(bytes).digest('hex')
    assert.match(created.id, uuid)
    assert.match(created.operation_id, uuid)
    assert.equal(new URL(page.url()).searchParams.get('project'), created.id)
    const detail = projects + '/' + created.id
    const actual = async () => {
      const result = page.waitForResponse(matches('GET', detail))
      await panel.getByRole('button', { name: 'Обновить', exact: true }).click()
      const response = await result
      assert.equal(response.status(), 200)
      const { data } = await response.json()
      assert.equal(data.company_id, company)
      assert.equal(data.operation_id, created.operation_id)
      return data
    }
    const chatLink = panel.getByRole('link', { name: 'Чат проекта', exact: true })
    const retry = panel.getByRole('button', { name: 'Повторить подготовку', exact: true })
    await retry.waitFor({ timeout: 90000 })
    const degraded = await actual()
    assert.equal(degraded.provisioning_state, 'degraded')
    assert.equal(degraded.resources.drive, 'degraded')
    assert.equal(degraded.drive_id, undefined)
    assert.equal(await chatLink.count(), 0)
    assert.equal(await panel.getByText(/^ID диска /).count(), 0)
    await page.screenshot({ path: join(output, 'f2-2-created.png') })
    const [ack] = await Promise.all([page.waitForResponse(matches('PATCH', detail)), retry.click()])
    assert.equal(ack.status(), 204)
    assert.deepEqual(ack.request().postDataJSON(), { expectedVersion: degraded.version, retryOperationId: created.operation_id })
    // The stand restores Files only after the actual retry has been acknowledged.
    await writeFile(join(output, 'f2-2-retried.json'), JSON.stringify({ run, project: created.id,
      operation: created.operation_id, drive: degraded.resources.drive, retry: ack.status(), digest }))
    const until = Date.now() + 180000
    let project = await actual()
    while (project.provisioning_state !== 'ready' && Date.now() < until) {
      try {
        await chatLink.waitFor({ timeout: 5000 })
      } catch (error) {
        if (!(error instanceof errors.TimeoutError)) throw error
      }
      project = await actual()
    }
    assert.equal(project.provisioning_state, 'ready')
    assert.equal(project.resources.drive, 'ready')
    assert.ok(project.memberRefs.some((entry) => entry.userId === member.uid && entry.role === 'project_member'))
    for (const resource of [project.drive_id, project.chat_space_id, project.feed_group_id]) assert.match(resource, uuid)
    assert.equal(new Set([created.id, project.drive_id, project.chat_space_id, project.feed_group_id]).size, 4)
    await panel.getByText('ID диска ' + project.drive_id, { exact: true }).waitFor()
    assert.equal(await panel.locator('a[href*="folder="]').count(), 0)
    const tasks = await panel.getByRole('link', { name: 'Задачи', exact: true }).getAttribute('href')
    assert.equal(new URL(tasks, origin).searchParams.get('project'), created.id)
    const chatUrl = new URL(await chatLink.getAttribute('href'), origin)
    assert.equal(chatUrl.pathname, '/messenger/chats')
    assert.equal(chatUrl.searchParams.get('kind'), 'channel')
    assert.equal(chatUrl.searchParams.get('chat'), project.chat_space_id)
    await page.keyboard.press('Escape')
    await panel.waitFor({ state: 'hidden' })
    const trigger = exact(title)
    await trigger.click()
    await panel.getByRole('link', { name: 'Чат проекта' }).waitFor()
    await page.keyboard.press('Escape')
    await page.waitForFunction((name) => document.activeElement?.textContent?.trim() === name, title)
    await page.goto(screen + '&project=' + created.id)
    await panel.getByRole('link', { name: 'Чат проекта' }).waitFor()
    await page.setViewportSize({ width: 390, height: 844 })
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true)
    await page.screenshot({ path: join(output, 'f2-2-project-mobile.png') })
    const channel = project.chat_space_id
    const historyPath = api + 'comms/channels/' + channel + '/messages'
    const resolveChannel = (expectedRole) => (response) => {
      if (!matches('POST', api + 'comms/discussions/resolve')(response)) return false
      const request = response.request()
      const subject = request.postDataJSON()?.subject
      return subject?.type === 'channel' && subject.id === channel &&
        request.headers()['flexcrm-active-role'] === expectedRole && request.headers()['flexcrm-company-id'] === company
    }
    async function openChat(target, expectedRole, navigate) {
      const subscribed = target.waitForEvent('websocket', (socket) => new URL(socket.url()).pathname.startsWith('/app/'))
        .then((socket) => socket.waitForEvent('framereceived', ({ payload }) =>
          JSON.parse(payload.toString()).event === 'pusher_internal:subscription_succeeded'))
      const [resolution, history, frame] = await Promise.all([
        target.waitForResponse(resolveChannel(expectedRole)),
        target.waitForResponse(matches('GET', historyPath)),
        subscribed,
        navigate(),
      ])
      assert.equal(resolution.status(), 200)
      const grant = await resolution.json()
      assert.equal(grant.space, 'messenger')
      assert.equal(grant.channelId, channel)
      assert.ok(grant.capabilities.includes('read'))
      assert.equal(history.status(), 200)
      assert.equal(history.request().headers()['x-discussion-channel'], channel)
      const subscription = JSON.parse(frame.payload.toString()).channel
      assert.equal(subscription, 'private-chatom.tenant.' + account.replaceAll('-', '') + '.msg.' + channel + '.v' + grant.accessEpoch)
      await target.locator('[data-channel-id="' + channel + '"]').getByTestId('message-list').waitFor()
      if (expectedRole === role) await target.getByTestId('composer-input').waitFor()
      return subscription
    }
    // Withhold only the first directory page. Resolution, history and Reverb must still come from Messenger.
    const directoryUrl = '**' + api + 'comms/channels'
    let missedDirectory = false
    await page.route(directoryUrl, (route) => {
      missedDirectory = true
      return route.abort('failed')
    })
    const opened = await openChat(page, role, () => chatLink.click())
    assert.ok(missedDirectory)
    await page.unroute(directoryUrl)
    const reconnected = await openChat(page, role, () => page.reload())
    assert.equal(reconnected, opened)
    await page.screenshot({ path: join(output, 'f2-2-chat-mobile.png') })

    const peer = await login(member)
    const peerPage = await peer.newPage()
    chatUrl.searchParams.set('workspace', account)
    chatUrl.searchParams.set('company', company)
    const joined = await openChat(peerPage, member.role, () => credentials(peerPage, member.role, chatUrl.href))
    assert.equal(joined, opened)
    await page.setViewportSize({ width: 1440, height: 900 })
    await page.goto(screen + '&project=' + created.id)
    const [removal] = await Promise.all([
      page.waitForResponse(matches('POST', detail + '/members')),
      panel.getByRole('button', { name: 'Убрать', exact: true }).click(),
    ])
    assert.equal(removal.status(), 200)
    const { data: removed } = await removal.json()
    assert.equal(removed.user_id, member.uid)
    assert.equal(removed.action, 'remove')
    assert.ok(removed.acl_epoch > project.acl_epoch)
    await peerPage.getByText('Доступ к обсуждению отозван', { exact: true }).waitFor()
    const [denial] = await Promise.all([peerPage.waitForResponse(resolveChannel(member.role)), peerPage.reload()])
    assert.equal(denial.status(), 403)
    await peerPage.getByText('Обсуждение недоступно', { exact: true }).waitFor()
    assert.equal(await peerPage.getByTestId('message-list').count(), 0)
    assert.equal(await peerPage.getByTestId('composer-input').count(), 0)
    await peerPage.screenshot({ path: join(output, 'f2-2-revoked.png') })
    await peer.close()
    await writeFile(join(output, 'f2-2.json'), JSON.stringify({ run, created, retried: true, attempts: records.length,
      digest, drive: project.drive_id, chat: channel, group: project.feed_group_id, missedDirectory, opened, reconnected,
      joined, removed, denied: denial.status() }))
  }
  await context.close()
} finally {
  await browser.close()
}
