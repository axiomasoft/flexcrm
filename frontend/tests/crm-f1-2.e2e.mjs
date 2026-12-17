import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { readFile, realpath, writeFile } from 'node:fs/promises'
import { relative, resolve } from 'node:path'
import { setTimeout as delay } from 'node:timers/promises'
import { chromium } from 'playwright'

const {
  CRM_TEST_BASE_URL: origin, CRM_TEST_MODE: mode, CRM_FIXTURE_MANIFEST: manifest,
  CRM_F12_OUTPUT: evidence, CRM_F12_STAGE: stage = 'candidate',
  FLEXCRM_TEST_RUN_ID: run, FLEXCRM_PROFILE: profile,
} = process.env
const api = '/api/v1/'
const workspace = `${api}ui/workspace/`
const uuid = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/
assert.ok(mode === 'local' && profile === 'm1-mvp' && /^[a-f0-9]{8}$/.test(run))
assert.ok(['candidate', 'rollback'].includes(stage) && manifest && evidence)
assert.match(origin, /^http:\/\/127\.0\.0\.1:[1-9][0-9]*$/)
const output = await realpath(evidence)
assert.ok(relative(resolve(import.meta.dirname, '../..'), output).startsWith('../'))
const data = JSON.parse(await readFile(manifest, 'utf8'))
assert.ok(data.synthetic && data.environment === 'testing' && data.run_id === run)
assert.equal(data.origins.local, origin)
assert.notEqual(data.origins.product, origin)
const { north, south, west, actors, objects } = data
assert.equal(north.account, south.account)
assert.notEqual(north.account, west.account)
assert.equal(new Set([north.company, south.company, west.company]).size, 3)
for (const { account, company, database } of [north, south, west]) {
  assert.match(account, uuid)
  assert.match(company, uuid)
  assert.equal(database, `acc_${account.replaceAll('-', '').slice(0, 16)}_sim_${run}_test`)
}
for (const { uid, role, email } of [actors.anna, actors.boris, actors.west]) {
  assert.match(uid, uuid)
  assert.match(role, uuid)
  assert.match(email, /^[^@]+@[^@]+\.test$/)
}
assert.match(actors.anna.second, uuid)
for (const id of [objects.project, objects.file, objects.assigned, objects.revisionNode]) assert.match(id, uuid)

const checks = []
const pageErrors = []
const browser = await chromium.launch()

async function login(actor, scope, viewport = { width: 1440, height: 900 }) {
  const context = await browser.newContext({ baseURL: origin, viewport, serviceWorkers: 'block' })
  context.setDefaultTimeout(12000)
  await context.route('**/*', (route) => new URL(route.request().url()).origin === origin ? route.continue() : route.abort())
  const headers = { Origin: origin, Referer: `${origin}/login`, Accept: 'application/json' }
  assert.equal((await context.request.get('/sanctum/csrf-cookie', { headers })).status(), 204)
  async function post(url, body, expected = 200) {
    const csrf = (await context.cookies(origin)).find(({ name }) => name === 'XSRF-TOKEN')
    assert.ok(csrf)
    const operationId = randomUUID()
    const response = await context.request.post(url, {
      headers: { ...headers, 'X-XSRF-TOKEN': decodeURIComponent(csrf.value), 'Idempotency-Key': operationId },
      data: body,
      maxRedirects: 0,
    })
    const status = response.status()
    assert.equal(status, expected, url)
    const result = await response.json()
    checks.push({ operation: url, operationId, status, fields: Object.keys(result).sort() })
    return result
  }
  const login = await post(`${api}auth/login`, { email: actor.email, password: actor.password, device_name: 'S06 F1.2' })
  assert.ok(login.accounts.some((account) => account.account_id === scope.account))
  const binding = await post(`${api}auth/switch-account`, { account_id: scope.account, company_id: scope.company })
  assert.ok(binding.assertion && binding.account_id === scope.account && binding.company_id === scope.company)
  headers.Authorization = `Bearer ${binding.assertion}`
  headers['FlexCrm-Company-Id'] = scope.company
  async function bootstrap() {
    const response = await context.request.get(`${api}ui/bootstrap`, { headers })
    assert.equal(response.status(), 200)
    const { context: active } = await response.json()
    assert.equal(active.company_id, scope.company)
    headers['FlexCrm-Active-Role'] = active.active_role_id
    return active
  }
  let active = await bootstrap()
  if (active.active_role_id !== actor.role) {
    await post(`${api}auth/switch-role`, { company_id: scope.company, role_id: actor.role })
    headers['FlexCrm-Active-Role'] = actor.role
    active = await bootstrap()
  }
  assert.equal(active.active_role_id, actor.role)
  const page = await context.newPage()
  page.on('pageerror', (error) => pageErrors.push(error.message))
  page.on('response', (response) => {
    const operation = new URL(response.url()).pathname
    const operationId = response.request().headers()['idempotency-key']
    if ((operation.startsWith(workspace) || operation === `${api}auth/switch-role`) && uuid.test(operationId)) {
      checks.push({ operation, operationId, status: response.status() })
    }
  })
  return { context, page, post, active }
}

function url(path, query, scope = north) {
  return `${path}?${new URLSearchParams({ workspace: scope.account, company: scope.company, ...query })}`
}

async function focused(locator) {
  try {
    await locator.and(locator.page().locator(':focus')).waitFor()
  } catch (error) {
    const state = await locator.evaluate((element) => ({
      expected: { tag: element.tagName, panel: element.closest('[data-workspace-panel]')?.getAttribute('data-workspace-panel') },
      active: { tag: document.activeElement.tagName, label: document.activeElement.getAttribute('aria-label') },
      panels: [...document.querySelectorAll('[data-workspace-panel]')].map((node) => ({
        layer: node.dataset.workspacePanel, inert: node.inert, visible: node.getClientRects().length > 0,
      })),
    })).catch(() => undefined)
    throw new Error(`Focus restoration failed: ${JSON.stringify(state)}`, { cause: error })
  }
}

async function documentTitle(panel) {
  const input = panel.getByRole('textbox', { name: 'Название документа', exact: true })
  const heading = panel.getByRole('heading', { name: objects.fileName, exact: true })
  await input.or(heading).waitFor()
  if (await input.count()) assert.equal(await input.inputValue(), objects.fileName)
}

async function collaborationGate(page) {
  let pending = null
  let connected
  page.on('websocket', (socket) => {
    if (new URL(socket.url()).pathname === '/collaboration') connected = socket
  })
  await page.routeWebSocket((address) => address.pathname === '/collaboration', (socket) => {
    const server = socket.connectToServer()
    socket.onMessage((frame) => {
      if (pending) pending.push(() => server.send(frame))
      else server.send(frame)
    })
  })
  return {
    hold() { pending = [] },
    release() {
      const buffered = pending
      pending = null
      for (const forward of buffered) forward()
    },
    discard() { pending = null },
    socket: () => connected,
  }
}

const unsavedWarning = (page) => page.getByText('Дождитесь сохранения правок или скопируйте текст перед выходом.')

const screenshot = (page, name) => page.screenshot({
  path: resolve(output, `${stage}-${name}.png`), animations: 'disabled', caret: 'hide',
})

try {
  const anna = await login(actors.anna, north)
  const { page } = anna
  const collaboration = await collaborationGate(page)
  const title = `S06-Panel-${run}-${randomUUID().slice(0, 8)}`
  const task = await anna.post(`${workspace}task`, {
    title, project_id: objects.project, assignee_id: actors.anna.uid, priority: 2, requires_acceptance: false,
  })
  assert.match(task.id, uuid)
  const message = 'S06-F1.2-исходное-сообщение'
  const sent = await anna.post(`${workspace}send`, { kind: 'task', id: task.id, text: message, client_id: randomUUID() })
  assert.ok(sent.messages.some((item) => item.body === message))
  const taskPanel = page.getByRole('dialog', { name: 'Задача', exact: true })
  const docPanel = page.getByRole('dialog', { name: 'Документ', exact: true })
  const projectPanel = page.getByRole('dialog', { name: objects.projectName, exact: true })
  const row = page.getByRole('button', { name: title, exact: true })
  const docTrigger = taskPanel.getByRole('button', { name: objects.fileName, exact: true })
  const nested = url('/work/tasks', { project: objects.project, q: title, task: task.id, panels: `document:${objects.file}` })
  await page.goto(url('/work/projects', { project: objects.project }))
  await projectPanel.getByRole('link', { name: 'Задачи', exact: true }).click()
  await page.getByLabel('Поиск по задачам').fill(title)
  await page.waitForURL((location) => location.searchParams.get('q') === title)
  await row.focus()
  await page.keyboard.press('Enter')
  await taskPanel.getByRole('heading', { name: title }).waitFor()

  if (stage === 'rollback') {
    assert.equal(await docTrigger.count(), 0)
    await page.goto(nested)
    await page.waitForURL((location) => !location.searchParams.has('panels'))
    await taskPanel.getByRole('heading', { name: title }).waitFor()
    await page.keyboard.press('Escape')
    await row.waitFor()
    assert.equal(new URL(page.url()).searchParams.get('project'), objects.project)
    checks.push({ name: 'Rollback preserves legacy task links and project list', pass: true })
  } else {
    await screenshot(page, 'task-before-document')
    await docTrigger.focus()
    await page.keyboard.press('Enter')
    await documentTitle(docPanel)
    const editor = docPanel.getByRole('textbox', { name: 'Текст документа', exact: true })
    await editor.waitFor()
    const activeSocket = collaboration.socket()
    assert.ok(activeSocket && !activeSocket.isClosed())
    collaboration.hold()
    const edit = `S06-F1.2-несохранённая-правка-${randomUUID().slice(0, 8)}`
    await editor.fill(edit)
    await page.keyboard.press('Escape')
    await unsavedWarning(page).first().waitFor()
    assert.equal(new URL(page.url()).searchParams.get('panels'), `document:${objects.file}`)
    await page.goBack()
    await unsavedWarning(page).nth(1).waitFor()
    await page.waitForURL((location) => location.searchParams.get('panels') === `document:${objects.file}`)
    assert.equal((await editor.textContent()).trim(), edit)
    assert.equal(collaboration.socket(), activeSocket)
    assert.equal(activeSocket.isClosed(), false)
    collaboration.release()
    await docPanel.getByText('Сохранено', { exact: true }).waitFor()
    await screenshot(page, 'document')
    assert.equal(new URL(page.url()).searchParams.get('panels'), `document:${objects.file}`)
    await page.reload()
    await documentTitle(docPanel)
    await editor.waitFor()
    assert.equal((await editor.textContent()).trim(), edit)
    await page.keyboard.press('Escape')
    await docPanel.waitFor({ state: 'hidden' })
    await focused(docTrigger)
    await page.goBack()
    await taskPanel.waitFor({ state: 'hidden' })
    await focused(row)
    assert.equal(new URL(page.url()).searchParams.get('q'), title)
    assert.equal(new URL(page.url()).searchParams.get('project'), objects.project)
    await screenshot(page, 'list-after-back')
    checks.push({ name: 'Project → task → document preserves reload, Escape, Back, filter and focus', pass: true })
    checks.push({ name: 'Pending document writes retain URL, content and socket for Back and Escape until acknowledgment', pass: true })

    await row.click()
    await docTrigger.click()
    await documentTitle(docPanel)
    await page.goBack()
    await focused(docTrigger)
    await page.goBack()
    await focused(row)
    checks.push({ name: 'Back twice returns through the task to the original project row', pass: true })

    await page.goto(url('/messenger/tasks', { chat: task.id }))
    const openFromChat = page.getByRole('button', { name: 'Открыть', exact: true })
    const sourceMessage = page.locator('[data-workspace-list]').getByRole('log').getByText(message)
    await sourceMessage.waitFor()
    await openFromChat.focus()
    await page.keyboard.press('Enter')
    await taskPanel.getByRole('button', { name: objects.projectName, exact: true }).click()
    await projectPanel.waitFor()
    await page.goBack()
    await focused(taskPanel.getByRole('button', { name: objects.projectName, exact: true }))
    await page.goBack()
    await focused(openFromChat)
    await sourceMessage.waitFor()
    checks.push({ name: 'Chat → canonical task → project returns to its initiating chat and message', pass: true })

    const unrelated = url('/work/tasks', { task: task.id, panels: `document:${objects.revisionNode}` })
    await page.goto(unrelated)
    await page.waitForURL((location) => !location.searchParams.has('panels'))
    await taskPanel.getByRole('heading', { name: title }).waitFor()
    assert.equal(await docPanel.count(), 0)
    checks.push({ name: 'Repair truncates a document path outside the authorized project folder', pass: true })

    const mobile = await anna.context.newPage()
    const mobileCollaboration = await collaborationGate(mobile)
    await mobile.setViewportSize({ width: 390, height: 844 })
    await mobile.goto(nested)
    const mobileDocument = mobile.getByRole('dialog', { name: 'Документ', exact: true })
    await documentTitle(mobileDocument)
    const mobileEditor = mobileDocument.getByRole('textbox', { name: 'Текст документа', exact: true })
    await mobileEditor.waitFor()
    assert.equal(await mobile.locator('[data-workspace-panel]:visible').count(), 1)
    assert.ok(await mobile.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
    await screenshot(mobile, 'mobile-document')
    mobileCollaboration.hold()
    await mobileEditor.fill(`${edit} · прямой вход`)
    await mobile.keyboard.press('Escape')
    await unsavedWarning(mobile).waitFor()
    assert.equal(new URL(mobile.url()).searchParams.get('panels'), `document:${objects.file}`)
    mobileCollaboration.release()
    await mobileDocument.getByText('Сохранено', { exact: true }).waitFor()
    await mobile.keyboard.press('Escape')
    await mobile.waitForURL((location) => location.searchParams.get('task') === task.id && !location.searchParams.has('panels'))
    await unsavedWarning(mobile).waitFor({ state: 'hidden' })
    await mobile.getByRole('dialog', { name: 'Задача', exact: true }).getByRole('button', { name: objects.fileName, exact: true }).click()
    await mobileEditor.waitFor()
    mobileCollaboration.hold()
    await mobileEditor.fill(`${edit} · отзыв права`)
    const unloadBlocked = () => mobile.evaluate(() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true })))
    assert.equal(await unloadBlocked(), true)
    const revoked = mobile.waitForResponse((response) => response.url().endsWith('/workspace/document-info') && response.status() === 403)
    await mobile.route('**/api/v1/ui/workspace/document-info', (route) => route.fulfill({ status: 403, json: { status: 403 } }), { times: 1 })
    await mobile.evaluate((company) => {
      const channel = new BroadcastChannel('flexcrm.workspace.v1')
      channel.postMessage({ company, change: 'drive' })
      channel.close()
    }, north.company)
    await revoked
    await mobile.waitForURL((location) => !location.searchParams.has('panels'))
    await mobileEditor.waitFor({ state: 'detached' })
    mobileCollaboration.discard()
    assert.equal(await unloadBlocked(), false)
    assert.equal(await unsavedWarning(mobile).count(), 0)
    assert.equal(await mobile.getByRole('button', { name: objects.fileName, exact: true }).count(), 0)
    await mobile.close()
    checks.push({ name: '390 px direct entry displays only the top panel', pass: true })
    checks.push({ name: 'Dirty document blocks direct close and verified denial forces cleanup without a dirty warning', pass: true })

    await anna.post(`${workspace}assignment`, {
      user: actors.boris.uid, role: actors.boris.role, enabled: true,
      all_projects: false, chat_write: true, disk_write: false, task_submit: true,
    })
    const boris = await login(actors.boris, north)
    const draftUrl = url('/messenger/tasks', { chat: objects.assigned })
    await boris.page.goto(draftUrl)
    const draft = boris.page.getByRole('textbox', { name: 'Сообщение', exact: true })
    const draftText = `S06-Draft-B-${run}`
    await draft.fill(draftText)
    await boris.page.getByText(/Хранить черновик на устройстве/).click()
    await boris.page.reload()
    await draft.waitFor()
    assert.equal(await draft.inputValue(), draftText)
    const stored = await boris.page.evaluate((marker) => Object.entries(localStorage)
      .filter(([key, value]) => key.startsWith('flexcrm.draft.v1:') && value.includes(marker)), draftText)
    assert.equal(stored.length, 1)
    await page.evaluate((entries) => entries.forEach(([key, value]) => localStorage.setItem(key, value)), stored)
    await page.goto(draftUrl)
    const annaDraft = page.getByRole('textbox', { name: 'Сообщение', exact: true })
    await annaDraft.waitFor()
    assert.equal(await annaDraft.inputValue(), '')
    await boris.page.goto(nested)
    await boris.page.waitForURL((location) => !location.searchParams.has('task') && !location.searchParams.has('panels'))
    assert.equal(await boris.page.getByText(objects.fileName, { exact: true }).count(), 0)
    assert.equal(await boris.page.getByText(title, { exact: true }).count(), 0)
    await screenshot(boris.page, 'denied')
    checks.push({ name: 'B draft is invisible to A in shared storage and denied direct paths leak no titles', pass: true })
    await boris.context.close()

    await page.goto(url('/work/tasks', { project: objects.project, q: title }))
    await row.waitFor()
    const captured = Promise.withResolvers()
    const release = Promise.withResolvers()
    const settled = Promise.withResolvers()
    const pattern = `**${workspace}view`
    await page.route(pattern, async (route) => {
      if (route.request().postDataJSON().view !== 'task') return route.continue()
      try {
        const response = await route.fetch()
        captured.resolve(response)
        await release.promise
        await route.fulfill({ response }).catch(() => {})
      } catch (error) {
        captured.reject(error)
      } finally {
        settled.resolve()
      }
    })
    try {
      await row.click()
      const response = await captured.promise
      assert.equal(response.status(), 200)
      assert.ok((await response.json()).tasks.some((item) => item.id === task.id))
      await page.evaluate((markers) => {
        window.f12Exposure = false
        new MutationObserver(() => {
          const value = [...document.querySelectorAll('[data-workspace-panel]')].map((element) => element.textContent).join(' ')
          if (markers.some((marker) => value.includes(marker) || document.title.includes(marker))) window.f12Exposure = true
        }).observe(document.documentElement, { subtree: true, childList: true, characterData: true })
      }, [title, objects.fileName])
      const nextRole = anna.active.switchable_roles.find((role) => role.role_id === actors.anna.second)
      assert.ok(nextRole)
      await page.getByRole('button', { name: 'Меню профиля' }).click()
      const switched = page.waitForResponse((response) => new URL(response.url()).pathname === `${api}auth/switch-role`)
      await page.getByRole('button', { name: nextRole.name, exact: true }).click()
      assert.equal((await switched).status(), 200)
      await page.waitForURL((location) => !location.searchParams.has('task'))
      await delay(2000)
      release.resolve()
      await settled.promise
      await page.evaluate(() => new Promise(requestAnimationFrame))
      assert.equal(await page.evaluate(() => window.f12Exposure), false)
      assert.equal(await page.locator('[data-workspace-panel]').count(), 0)
      checks.push({ name: 'Delayed real response from prior role never appears after switching roles', pass: true })
    } finally {
      release.resolve()
      await page.unroute(pattern)
    }
  }
  assert.deepEqual(pageErrors, [])
  await writeFile(resolve(output, `${stage}-assertions.json`), JSON.stringify(checks, null, 2))
  console.log(JSON.stringify({ stage, assertions: checks.length, skipped: 0 }))
} finally {
  await browser.close()
}
